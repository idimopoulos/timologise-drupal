<?php

declare(strict_types=1);

namespace Drupal\timologise\Service;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\timologise\DocumentType\DocumentTypeRuleInterface;
use Drupal\timologise\Entity\TimologiseInstance;
use Drupal\timologise\Entity\TimologiseInvoice;
use Drupal\timologise\Event\DocumentEvent;
use Drupal\timologise\Series\SeriesResolverInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use TimologiseOnline\Client\ErrorCode;
use TimologiseOnline\Client\TimologiseClient;
use TimologiseOnline\Client\TimologiseException;
use TimologiseOnline\Document\DocumentType;
use TimologiseOnline\Issue\DocumentIssuer;
use TimologiseOnline\Issue\Outcome;
use TimologiseOnline\Model\Customer;

/**
 * An order's fiscal documents: what the site calls.
 *
 * IssueFor() and creditFor() only create the record and queue it: the site
 * decides when a document is owed (journal9: at the transaction, which for a
 * bank transfer is checkout completion), and nothing here talks to the API in
 * that request. The queue worker and cron take it from there with process(),
 * which runs the library's protocol (DocumentIssuer): draft under an external
 * reference, save the draft id, issue, then collect, retransmit or wait as the
 * document's state says.
 *
 * Retries: quick, then hourly, for about two days (SCHEDULE, MAX_ATTEMPTS).
 * A refusal on the business's side (no licence, provider not authorised,
 * issuer profile incomplete) stops after the library's limit of three in a
 * row: the record is Failed and needs attention. Once a person has fixed the
 * cause, retry() starts it again.
 */
class OrderDocuments {

  /**
   * The queue the worker takes records from.
   */
  public const QUEUE = 'timologise_issue';

  /**
   * Seconds before each further attempt: quick at first, then hourly.
   *
   * Most waits are short (a busy series, a blip at the provider); a document
   * the provider holds is theirs to transmit and may take a while.
   */
  public const SCHEDULE = [60, 300, 900, 1800, 3600];

  /**
   * Attempts before leaving it to a person: about two days.
   */
  public const MAX_ATTEMPTS = 50;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected InstanceRepository $instances,
    protected ClientFactory $clients,
    protected DocumentTypeRuleInterface $documentTypes,
    protected SeriesResolverInterface $series,
    protected OrderPayloadBuilder $payloads,
    protected QueueFactory $queueFactory,
    protected TimeInterface $time,
    protected EventDispatcherInterface $eventDispatcher,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Queues the order's own document. Safe to call again.
   *
   * The type is decided here, once (timologise.document_type), and the
   * payment method from the gateway. The series is chosen when the draft is
   * made, from the group, the gateway and the type
   * (timologise.series_resolver).
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order.
   * @param string|null $seriesGroup
   *   What the order issues under, for choosing the series: journal9 passes
   *   its journal or conference. NULL for none.
   * @param string|null $gatewayId
   *   The payment gateway, when it is not the order's own.
   *
   * @return \Drupal\timologise\Entity\TimologiseInvoice|null
   *   The record (existing or new), or NULL when no business issues for the
   *   order's store.
   */
  public function issueFor(OrderInterface $order, ?string $seriesGroup = NULL, ?string $gatewayId = NULL): ?TimologiseInvoice {
    $instance = $this->instanceFor($order);

    if ($instance === NULL) {
      return NULL;
    }

    $existing = $this->invoiceOf($order);

    if ($existing !== NULL) {
      return $existing;
    }

    $gatewayId ??= $this->gatewayIdOf($order);
    $failure = NULL;

    try {
      $type = $this->documentTypes->typeFor($order);
    }
    catch (\Exception $e) {
      $type = '';
      $failure = sprintf('Could not decide the document type: %s', $e->getMessage());
    }

    $record = TimologiseInvoice::create([
      'order_id' => $order->id(),
      'record_key' => TimologiseInvoice::KEY_INVOICE,
      'instance' => $instance->id(),
      'document_type' => $type,
      'series_group' => $seriesGroup ?? '',
      'gateway' => $gatewayId ?? '',
      'payment_method' => $instance->paymentMethodFor($gatewayId, $this->pluginOf($gatewayId)),
      'external_reference' => $instance->references()->order((string) $order->id()),
    ]);

    if ($failure !== NULL) {
      $record->set('state', TimologiseInvoice::FAILED);
      $record->set('failure', $failure);
      $record->set('needs_attention', TRUE);
      $record->save();
      $this->dispatch(DocumentEvent::NEEDS_ATTENTION, $record, $order);

      return $record;
    }

    $record->save();
    $this->enqueue($record);

    return $record;
  }

  /**
   * Queues the credit note cancelling the order's document. Safe to call again.
   *
   * The whole document, through POST /invoices/{id}/credit: the instance
   * drafts it from the original, lines and classification included, and it is
   * issued like any other. 5.1 against an invoice, 11.4 against a receipt,
   * numbered from the series the series resolver gives for that type under the
   * original's group and gateway, or the business's first one when none is
   * mapped.
   *
   * @return \Drupal\timologise\Entity\TimologiseInvoice|null
   *   The credit note's record, or NULL when the order has no issued document
   *   to credit (nothing was issued yet, or nothing is owed).
   */
  public function creditFor(OrderInterface $order): ?TimologiseInvoice {
    $existing = $this->creditNoteOf($order);

    if ($existing !== NULL) {
      return $existing;
    }

    $original = $this->invoiceOf($order);
    $instance = $original === NULL ? NULL : $this->instanceById((string) $original->get('instance')->value);

    // The API credits only what AADE has.
    if ($original === NULL || !$original->isIssued() || $instance === NULL) {
      return NULL;
    }

    $record = TimologiseInvoice::create([
      'order_id' => $order->id(),
      'record_key' => TimologiseInvoice::KEY_CREDIT,
      'instance' => $instance->id(),
      'document_type' => DocumentType::creditNoteFor($original->getDocumentType()),
      'credits' => $original->id(),
      'series_group' => $original->get('series_group')->value,
      'gateway' => $original->get('gateway')->value,
      'payment_method' => $original->getPaymentMethod(),
      'external_reference' => $instance->references()->of('credit', (string) $order->id()),
    ]);
    $record->save();
    $this->enqueue($record);

    return $record;
  }

  /**
   * The order's own document, in whatever state.
   */
  public function invoiceOf(OrderInterface $order): ?TimologiseInvoice {
    return $this->recordOf($order, TimologiseInvoice::KEY_INVOICE);
  }

  /**
   * The credit note cancelling it, in whatever state.
   */
  public function creditNoteOf(OrderInterface $order): ?TimologiseInvoice {
    return $this->recordOf($order, TimologiseInvoice::KEY_CREDIT);
  }

  /**
   * Takes a record one run further, now. What the queue worker calls.
   *
   * Never throws for anything the instance says; the record holds the answer
   * and the next run is scheduled on it.
   *
   * @return \TimologiseOnline\Issue\Outcome|null
   *   What the protocol decided, or NULL when there was nothing to do.
   */
  public function process(TimologiseInvoice $record): ?Outcome {
    if ($record->isIssued() && $record->hasDetails()) {
      $this->schedule($record, NULL);
      $record->save();

      return NULL;
    }

    $wasIssued = $record->isIssued();
    $needed = $record->needsAttention();
    $order = $this->orderOf($record);
    $instance = $this->instanceById((string) $record->get('instance')->value);
    $outcome = NULL;

    try {
      if ($order === NULL || $instance === NULL) {
        throw new TimologiseException('The order or its business no longer exists.', ErrorCode::NotConfigured->value);
      }

      $client = $this->clients->forInstance($instance);

      if ($wasIssued) {
        $outcome = new Outcome($record->toRecord());
      }
      else {
        $outcome = $this->runProtocol($record, $order, $instance, $client);
      }

      $record->set('error_code', $outcome->errorCode);
      $record->set('needs_attention', $outcome->needsAttention());

      if ($outcome->isIssued()) {
        if ($record->get('issued')->isEmpty()) {
          $record->set('issued', $this->time->getRequestTime());
        }

        $this->fetchDetails($record, $client);
      }
    }
    catch (TimologiseException $e) {
      // Building the client: the key is missing, the business is gone.
      $outcome = $this->stopped($record, $e->getMessage(), $e->errorCode());
    }
    catch (\Exception $e) {
      // Anything but the instance's answer: a bug or a broken order. Recorded
      // for a person rather than retried for ever by the queue.
      $this->logger->error('Order @order: document @id could not be processed: @class @reason', [
        '@order' => $record->getOrderId(),
        '@id' => $record->id(),
        '@class' => get_class($e),
        '@reason' => $e->getMessage(),
      ]);
      $outcome = $this->stopped($record, $e->getMessage(), NULL);
    }

    $this->schedule($record, $outcome);
    $record->save();

    if (!$wasIssued && $record->isIssued()) {
      $this->dispatch(DocumentEvent::ISSUED, $record, $order);
    }
    elseif (!$needed && $record->needsAttention()) {
      $this->logger->warning('Order @order: @type needs attention: @reason', [
        '@order' => $record->getOrderId(),
        '@type' => $record->getDocumentType(),
        '@reason' => (string) $record->getFailure(),
      ]);
      $this->dispatch(DocumentEvent::NEEDS_ATTENTION, $record, $order);
    }

    return $outcome;
  }

  /**
   * Starts a record again once a person has fixed what stopped it.
   */
  public function retry(TimologiseInvoice $record): void {
    $record->set('attempts', 0);
    $record->set('needs_attention', FALSE);
    $record->set('next_attempt', $this->time->getRequestTime());
    $record->save();
    $this->enqueue($record);
  }

  /**
   * Queues every record whose next attempt is due. Cron calls this.
   *
   * @return int
   *   How many were queued.
   */
  public function queueDue(): int {
    $ids = $this->entityTypeManager->getStorage('timologise_invoice')->getQuery()
      ->accessCheck(FALSE)
      ->condition('next_attempt', $this->time->getRequestTime(), '<=')
      ->condition('queued', 0)
      ->sort('next_attempt')
      ->range(0, 200)
      ->execute();

    $records = $this->entityTypeManager->getStorage('timologise_invoice')->loadMultiple($ids);

    foreach ($records as $record) {
      if ($record instanceof TimologiseInvoice) {
        $this->enqueue($record);
      }
    }

    return count($records);
  }

  /**
   * One run of the library's protocol for an unissued record.
   */
  protected function runProtocol(TimologiseInvoice $record, OrderInterface $order, TimologiseInstance $instance, TimologiseClient $client): Outcome {
    $issuer = new DocumentIssuer($client, new EntityDocumentStore($record));

    if ($record->isCreditNote()) {
      $original = $record->get('credits')->entity;

      if (!$original instanceof TimologiseInvoice || $original->getDraftId() === NULL) {
        throw new \LogicException('The document this credit note cancels is gone.');
      }

      // The credit type (5.1, or 11.4 against a receipt) under the original's
      // group and gateway. None mapped: NULL, and the instance numbers it from
      // the business's first series of that type (TIM-121).
      $seriesId = $this->series->seriesFor(
        $instance,
        $record->getDocumentType(),
        (string) $record->get('series_group')->value,
        (string) $record->get('gateway')->value,
      );

      if ($seriesId !== NULL) {
        $record->set('series_id', $seriesId);
      }

      return $issuer->credit($record->toRecord(), $original->getDraftId(), (string) $record->get('external_reference')->value, NULL, $seriesId);
    }

    if ($record->getDocumentType() === '') {
      throw new \LogicException('The record has no document type.');
    }

    return $issuer->issue($record->toRecord(), function () use ($record, $order, $instance, $client): array {
      $type = $record->getDocumentType();
      $group = (string) $record->get('series_group')->value;
      $gateway = (string) $record->get('gateway')->value;
      $seriesId = $this->series->seriesFor($instance, $type, $group, $gateway);

      if ($seriesId === NULL) {
        throw new TimologiseException(
          sprintf('No series is mapped for document type %s (series group "%s", gateway "%s").', $type, $group, $gateway),
          ErrorCode::NotConfigured->value,
        );
      }

      // Saved with the draft id, by the store, right after the create.
      $record->set('series_id', $seriesId);
      $payload = $this->payloads->build($order, $instance, $record, $seriesId);

      if (DocumentType::hasCounterparty($type)) {
        $buyer = $this->payloads->customer($order);
        $customer = $client->upsertCustomer($buyer);
        $this->assertSameBuyer($buyer, $customer);
        $payload['customer_id'] = $customer->id;
      }

      return $payload;
    });
  }

  /**
   * Refuses a placeholder VAT number answered with somebody else's customer.
   *
   * The instance finds an existing customer by VAT number and keeps it as it
   * is. A placeholder (000000000, N/A: a buyer whose country issues no number)
   * is shared by unrelated buyers, so the second one would be invoiced in the
   * first one's name (TIM-264). Stopped before the draft: no number is spent,
   * and a person decides.
   *
   * @param array<string, mixed> $buyer
   *   The customer payload sent.
   * @param \TimologiseOnline\Model\Customer $customer
   *   The customer the instance answered with.
   *
   * @throws \TimologiseOnline\Client\TimologiseException
   */
  protected function assertSameBuyer(array $buyer, Customer $customer): void {
    $vat = (string) ($buyer['vat_number'] ?? '');

    if ($vat === '' || preg_match('/[1-9]/', $vat) === 1) {
      return;
    }

    $normalise = static fn (string $name): string => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));

    if ($normalise($customer->name) === $normalise((string) ($buyer['name'] ?? ''))) {
      return;
    }

    throw new TimologiseException(
      sprintf('The VAT number "%s" is a placeholder and timologise.online answered with another customer (#%d, %s). Issue this invoice by hand, or with a number unique to this buyer.', $vat, $customer->id, $customer->name),
      ErrorCode::ValidationFailed->value,
    );
  }

  /**
   * Reads what the record keeps beside the ΜΑΡΚ: QR URL, codes, links.
   *
   * A failure here never loses the ΜΑΡΚ: the record stays issued and the
   * next run asks again.
   */
  protected function fetchDetails(TimologiseInvoice $record, TimologiseClient $client): void {
    $id = $record->getDraftId();

    if ($id === NULL) {
      return;
    }

    try {
      $invoice = $client->getInvoice($id);
      $raw = $invoice->raw;
      $record->set('qr_url', is_string($raw['qr_url'] ?? NULL) ? $raw['qr_url'] : NULL);
      $record->set('uid_code', is_string($raw['uid'] ?? NULL) ? $raw['uid'] : NULL);
      $record->set('authentication_code', is_string($raw['authentication_code'] ?? NULL) ? $raw['authentication_code'] : NULL);

      if ($invoice->number !== NULL) {
        $record->set('document_number', $invoice->number);
      }

      // The instance's word on what it issued: a credit note is numbered from
      // its credit series, whatever was asked.
      if ($invoice->invoiceType !== NULL && $invoice->invoiceType !== '') {
        $record->set('document_type', $invoice->invoiceType);
      }

      $link = $client->link($id);
      $record->set('share_url', $link->url);
      $record->set('pdf_url', $link->pdfUrl);
    }
    catch (TimologiseException $e) {
      $this->logger->notice('Order @order: issued, but its details could not be read yet: @reason', [
        '@order' => $record->getOrderId(),
        '@reason' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Marks a record Failed for a person, keeping a ΜΑΡΚ it already has.
   */
  protected function stopped(TimologiseInvoice $record, string $reason, ?string $code): Outcome {
    if (!$record->isIssued()) {
      $record->set('state', TimologiseInvoice::FAILED);
    }

    $record->set('failure', $reason);
    $record->set('error_code', $code);
    $record->set('needs_attention', TRUE);

    return new Outcome($record->toRecord(), $code);
  }

  /**
   * Sets when the record is next due, or stops it after MAX_ATTEMPTS.
   */
  protected function schedule(TimologiseInvoice $record, ?Outcome $outcome): void {
    $unfinished = $outcome !== NULL && ($outcome->shouldRetry() || ($record->isIssued() && !$record->hasDetails()));

    if (!$unfinished) {
      $record->set('next_attempt', NULL);

      return;
    }

    $attempts = (int) $record->get('attempts')->value + 1;
    $record->set('attempts', $attempts);

    if ($attempts >= self::MAX_ATTEMPTS) {
      $record->set('next_attempt', NULL);
      $record->set('needs_attention', TRUE);

      if (!$record->isIssued()) {
        $record->set('failure', sprintf(
          'Stopped trying automatically after %d attempts. Last answer: %s',
          $attempts,
          $record->getFailure() ?? 'none',
        ));
      }

      return;
    }

    // The instance's own figure when it gave one: it knows when it will have
    // room, and asking sooner only spends another refusal.
    $delay = $outcome->retryAfter ?? 0;
    $delay = $delay > 0 ? $delay : self::SCHEDULE[min($attempts - 1, count(self::SCHEDULE) - 1)];
    $record->set('next_attempt', $this->time->getRequestTime() + $delay);
  }

  /**
   * Puts a record on the queue and marks it so cron does not add it twice.
   */
  protected function enqueue(TimologiseInvoice $record): void {
    $record->set('queued', TRUE);

    if ($record->get('next_attempt')->isEmpty()) {
      $record->set('next_attempt', $this->time->getRequestTime());
    }

    $record->save();
    $this->queueFactory->get(self::QUEUE)->createItem(['record_id' => $record->id()]);
  }

  /**
   * A record of an order by key.
   */
  protected function recordOf(OrderInterface $order, string $key): ?TimologiseInvoice {
    $records = $this->entityTypeManager->getStorage('timologise_invoice')->loadByProperties([
      'order_id' => $order->id(),
      'record_key' => $key,
    ]);
    $record = reset($records);

    return $record instanceof TimologiseInvoice ? $record : NULL;
  }

  /**
   * The business issuing for the order's store.
   */
  protected function instanceFor(OrderInterface $order): ?TimologiseInstance {
    $store = $order->getStore();

    return $store === NULL ? NULL : $this->instances->forStore($store);
  }

  /**
   * A business by id.
   */
  protected function instanceById(string $id): ?TimologiseInstance {
    $instance = $id === '' ? NULL : $this->entityTypeManager->getStorage('timologise_instance')->load($id);

    return $instance instanceof TimologiseInstance ? $instance : NULL;
  }

  /**
   * The order a record belongs to.
   */
  protected function orderOf(TimologiseInvoice $record): ?OrderInterface {
    $id = $record->getOrderId();
    $order = $id === NULL ? NULL : $this->entityTypeManager->getStorage('commerce_order')->load($id);

    return $order instanceof OrderInterface ? $order : NULL;
  }

  /**
   * The payment gateway the order was checked out with.
   *
   * Read through the generic entity API so commerce_payment stays optional.
   */
  protected function gatewayIdOf(OrderInterface $order): ?string {
    if (!$order->hasField('payment_gateway') || $order->get('payment_gateway')->isEmpty()) {
      return NULL;
    }

    $id = (string) $order->get('payment_gateway')->target_id;

    return $id !== '' ? $id : NULL;
  }

  /**
   * The plugin of a gateway, for suggesting its payment method.
   */
  protected function pluginOf(?string $gatewayId): ?string {
    if ($gatewayId === NULL || !$this->entityTypeManager->hasDefinition('commerce_payment_gateway')) {
      return NULL;
    }

    $gateway = $this->entityTypeManager->getStorage('commerce_payment_gateway')->load($gatewayId);

    return $gateway !== NULL && method_exists($gateway, 'getPluginId') ? (string) $gateway->getPluginId() : NULL;
  }

  /**
   * Tells the site.
   */
  protected function dispatch(string $name, TimologiseInvoice $record, ?OrderInterface $order): void {
    $this->eventDispatcher->dispatch(new DocumentEvent($record, $order), $name);
  }

}
