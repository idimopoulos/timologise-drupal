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
 * Credits a document that has already been transmitted.
 *
 * Never a correction. A document AADE has accepted is immutable, so money given
 * back is a second document pointing at the first — 5.1 against an invoice,
 * 11.4 against a retail receipt.
 *
 * Each refund gets its own credit note. Two partial refunds are two documents
 * and are not merged: they happened on different days for different amounts,
 * and a single note claiming otherwise would misstate both.
 */
class CreditNoteIssuer {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected InstanceRepository $instances,
    protected ClientFactory $clientFactory,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Credits an order for an amount refunded.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order being refunded.
   * @param string $amount
   *   The amount given back, as a decimal string.
   *
   * @return \Drupal\timologise\Entity\TimologiseInvoice|null
   *   The credit note record, or NULL when there is nothing to credit.
   */
  public function credit(OrderInterface $order, string $amount): ?TimologiseInvoice {
    $original = $this->originalFor($order);

    // Nothing was issued, so there is nothing to credit. A refund before the
    // document was transmitted is a cancelled sale, not a credited one.
    if ($original === NULL || !$original->isIssued()) {
      return NULL;
    }

    $instance = $this->instanceFor($original);

    if ($instance === NULL) {
      return NULL;
    }

    $type = DocumentType::creditNoteFor((string) $original->get('document_type')->value);
    $series = $instance->seriesFor($type);

    $record = TimologiseInvoice::create([
      'order_id' => $order->id(),
      'instance' => $instance->id(),
      'state' => TimologiseInvoice::PENDING,
      'document_type' => $type,
    ]);

    if ($series === NULL) {
      $record->recordFailure(
        sprintf('No series is mapped for document type %s.', $type),
        TRUE,
      );
      $record->save();

      return $record;
    }

    $record->set('series_id', $series);
    $record->save();

    $client = $this->clientFactory->forInstance($instance);

    try {
      $draft = $client->createDraft([
        'series_id' => $series,
        'issue_date' => date('Y-m-d'),
        // The document this answers. Without it the credit note is unrelated
        // (5.2), which says something different about the books.
        'correlated_invoice_id' => $original->getDraftId(),
        'lines' => [
          [
            'line_number' => 1,
            // One line for the amount given back. A line-per-original-line
            // credit note would need the refund to say which lines it covered,
            // and Commerce refunds carry an amount rather than a basket.
            'description' => sprintf('Επιστροφή για %s', $order->getOrderNumber() ?: $order->id()),
            'quantity' => '1',
            'measurement_unit' => 1,
            'unit_price' => $amount,
            'vat_category' => 1,
            'income_classification_category' => 'category1_1',
          ],
        ],
      ]);

      $record->recordDraft((int) $draft['data']['id'])->save();

      $issued = $client->issue((int) $record->getDraftId());
      $record->recordIssued($issued['data'] ?? [])->save();
    }
    catch (TimologiseException $e) {
      $record->recordFailure($e->getMessage(), !$e->isRetryable())->save();

      $this->logger->warning('Could not credit order @order: @reason', [
        '@order' => $order->id(),
        '@reason' => $e->getMessage(),
      ]);
    }

    return $record;
  }

  /**
   * The issued document a credit note would answer.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order.
   *
   * @return \Drupal\timologise\Entity\TimologiseInvoice|null
   *   The original, or NULL when none was issued.
   */
  protected function originalFor(OrderInterface $order): ?TimologiseInvoice {
    $records = $this->entityTypeManager->getStorage('timologise_invoice')
      ->loadByProperties([
        'order_id' => $order->id(),
        'state' => TimologiseInvoice::ISSUED,
      ]);

    foreach ($records as $record) {
      // Credit notes are records too; the original is the one that is not one.
      if (!$record instanceof TimologiseInvoice) {
        continue;
      }

      $type = (string) $record->get('document_type')->value;
      $creditNotes = [DocumentType::CREDIT_NOTE, DocumentType::RETAIL_CREDIT_NOTE];

      if (!in_array($type, $creditNotes, TRUE)) {
        return $record;
      }
    }

    return NULL;
  }

  /**
   * The business a record was issued through.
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
