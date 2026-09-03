<?php

declare(strict_types=1);

namespace Drupal\timologise\Service;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\timologise\Entity\TimologiseInstance;
use Drupal\timologise\Entity\TimologiseInvoice;
use Drupal\timologise\Exception\TimologiseException;
use Psr\Log\LoggerInterface;

/**
 * Issues the document an order requires, in two resumable steps.
 *
 * Step one creates a draft and writes its id here before anything else happens.
 * Step two issues that draft. A worker that dies between them resumes at step
 * two; one that dies during step two retries it, and because the draft id is
 * stable the API answers with the ΜΑΡΚ it already assigned rather than
 * transmitting a second document.
 *
 * Greek numbering is gapless by law, so that distinction is not tidiness — it
 * is the difference between a retry and a document number nobody can reuse.
 */
class OrderIssuer {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected InstanceRepository $instances,
    protected ClientFactory $clientFactory,
    protected DocumentTypeResolver $documentTypes,
    protected OrderPayloadBuilder $payloads,
    protected LoggerInterface $logger,
  ) {}

  /**
   * The record for an order, created if this is the first attempt.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order.
   *
   * @return \Drupal\timologise\Entity\TimologiseInvoice|null
   *   The record, or NULL when no business claims the order's store.
   */
  public function recordFor(OrderInterface $order): ?TimologiseInvoice {
    $store = $order->getStore();
    $instance = $store === NULL ? NULL : $this->instances->forStore($store);

    if ($instance === NULL) {
      // Not an error: a site may run a store that is not invoiced here.
      return NULL;
    }

    $existing = $this->entityTypeManager->getStorage('timologise_invoice')
      ->loadByProperties(['order_id' => $order->id()]);

    foreach ($existing as $record) {
      // Only the original document; credit notes are separate records and are
      // not resumed by an order being placed again.
      if ($record instanceof TimologiseInvoice && $record->get('document_type')->value !== NULL) {
        return $record;
      }
    }

    $record = TimologiseInvoice::create([
      'order_id' => $order->id(),
      'instance' => $instance->id(),
      'state' => TimologiseInvoice::PENDING,
      'document_type' => $this->documentTypes->forOrder($order),
    ]);
    $record->save();

    return $record;
  }

  /**
   * Takes the document as far as it can go.
   *
   * Safe to call repeatedly for the same order: an issued document is returned
   * untouched, a drafted one resumes at issuing, and a fresh one starts from
   * the draft.
   *
   * @param \Drupal\timologise\Entity\TimologiseInvoice $record
   *   The record to advance.
   *
   * @return \Drupal\timologise\Entity\TimologiseInvoice
   *   The same record, saved.
   *
   * @throws \Drupal\timologise\Exception\TimologiseException
   *   When the failure is worth retrying. Terminal failures are recorded on
   *   the document instead, because retrying them changes nothing.
   */
  public function advance(TimologiseInvoice $record): TimologiseInvoice {
    if ($record->isIssued()) {
      return $record;
    }

    $order = $this->entityTypeManager->getStorage('commerce_order')->load($record->getOrderId());
    $instance = $this->instanceFor($record);

    if (!$order instanceof OrderInterface || $instance === NULL) {
      $record->recordFailure('The order or its business no longer exists.', TRUE)->save();

      return $record;
    }

    $client = $this->clientFactory->forInstance($instance);
    $type = (string) $record->get('document_type')->value;
    $series = $instance->seriesFor($type);

    if ($series === NULL) {
      // A type nobody mapped cannot be issued, and no amount of retrying maps
      // it. Named plainly, because the fix is a setting rather than a wait.
      $record->recordFailure(
        sprintf('No series is mapped for document type %s.', $type),
        TRUE,
      )->save();

      return $record;
    }

    try {
      if ($record->getDraftId() === NULL) {
        // Built before anything is sent, so a rate nobody mapped stops the
        // order here rather than after a draft exists at the API.
        $draft = $client->createDraft($this->payloads->build($order, $instance, $series));
        // Saved immediately, before anything is transmitted. This is the whole
        // reason a later retry cannot produce a second document.
        $record->recordDraft((int) $draft['data']['id'])->set('series_id', $series)->save();
      }

      $issued = $client->issue((int) $record->getDraftId());
      $record->recordIssued($issued['data'] ?? []);

      // Asked for here rather than left to the customer's first visit: the
      // address is what turns a ΜΑΡΚ on an order page into a document somebody
      // can actually open, and a failure to mint one must not lose the ΜΑΡΚ.
      try {
        $link = $client->link((int) $record->getDraftId());

        if (isset($link['url'])) {
          $record->recordShareUrl((string) $link['url']);
        }
      }
      catch (TimologiseException $e) {
        $this->logger->notice('Issued order @order but could not mint its document address: @reason', [
          '@order' => $order->id(),
          '@reason' => $e->getMessage(),
        ]);
      }

      $record->save();
    }
    catch (TimologiseException $e) {
      $record->recordFailure($e->getMessage(), !$e->isRetryable())->save();

      $this->logger->warning('Order @order could not be issued: @reason', [
        '@order' => $order->id(),
        '@reason' => $e->getMessage(),
      ]);

      if ($e->isRetryable()) {
        throw $e;
      }
    }

    return $record;
  }

  /**
   * The business a record was created against.
   *
   * @param \Drupal\timologise\Entity\TimologiseInvoice $record
   *   The record.
   *
   * @return \Drupal\timologise\Entity\TimologiseInstance|null
   *   The business, or NULL when it has since been deleted.
   */
  protected function instanceFor(TimologiseInvoice $record): ?TimologiseInstance {
    $instance = $this->entityTypeManager->getStorage('timologise_instance')
      ->load((string) $record->get('instance')->value);

    return $instance instanceof TimologiseInstance ? $instance : NULL;
  }

}
