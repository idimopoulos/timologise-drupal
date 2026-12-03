<?php

declare(strict_types=1);

namespace Drupal\timologise\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\timologise\TimologiseInvoiceListBuilder;
use TimologiseOnline\Issue\DocumentRecord;
use TimologiseOnline\Issue\RecordState;

/**
 * What became of one document for one order.
 *
 * Its own entity rather than fields on the order because an order accumulates
 * documents over its life — an invoice, then the credit note that cancels it —
 * and a set of fields holds one.
 *
 * It is the Drupal side of the library's DocumentRecord: toRecord() and
 * applyRecord() translate, and the protocol itself (which call comes next,
 * when to stop) is timologise/php-client's. The draft id is the reason this is
 * written before anything is issued: a worker that dies mid-issue retries
 * against the same draft and is answered with the ΜΑΡΚ already assigned.
 *
 * The number, ΜΑΡΚ, QR URL and document link all come from timologise.online.
 * The module never allocates a fiscal number.
 */
#[ContentEntityType(
  id: 'timologise_invoice',
  label: new TranslatableMarkup('Timologise document'),
  label_collection: new TranslatableMarkup('Timologise documents'),
  base_table: 'timologise_invoice',
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
  ],
  handlers: [
    'list_builder' => TimologiseInvoiceListBuilder::class,
    'views_data' => 'Drupal\views\EntityViewsData',
  ],
  links: [
    'collection' => '/admin/commerce/timologise/documents',
  ],
  admin_permission: 'administer timologise',
)]
class TimologiseInvoice extends ContentEntityBase {

  /**
   * Not started: no draft exists yet.
   */
  public const PENDING = 'pending';

  /**
   * A draft exists at the API and its id is held here.
   */
  public const DRAFTED = 'drafted';

  /**
   * AADE accepted it and gave a ΜΑΡΚ.
   */
  public const ISSUED = 'issued';

  /**
   * Stopped for a person.
   */
  public const FAILED = 'failed';

  /**
   * Numbered and with the provider, who will transmit it: only collected.
   */
  public const HELD = 'held';

  /**
   * Numbered, and the transmission did not get through: only retransmitted.
   */
  public const UNSENT = 'unsent';

  /**
   * The record key of an order's own document.
   */
  public const KEY_INVOICE = 'invoice';

  /**
   * The record key of the credit note cancelling it.
   */
  public const KEY_CREDIT = 'credit';

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['order_id'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Order'))
      ->setSetting('target_type', 'commerce_order')
      ->setRequired(TRUE);

    $fields['record_key'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Which document of the order'))
      ->setDescription(new TranslatableMarkup('"invoice" for the order\'s own document, "credit" for the credit note cancelling it.'))
      ->setSetting('max_length', 32)
      ->setDefaultValue(self::KEY_INVOICE)
      ->setRequired(TRUE);

    $fields['instance'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Business'))
      ->setDescription(new TranslatableMarkup('The timologise business this was issued through.'))
      ->setSetting('max_length', 64);

    $fields['state'] = BaseFieldDefinition::create('list_string')
      ->setLabel(new TranslatableMarkup('State'))
      ->setSetting('allowed_values', [
        self::PENDING => 'Pending',
        self::DRAFTED => 'Drafted',
        self::HELD => 'Held by the provider',
        self::UNSENT => 'To retransmit',
        self::ISSUED => 'Issued',
        self::FAILED => 'Failed',
      ])
      ->setDefaultValue(self::PENDING)
      ->setRequired(TRUE);

    // Written before issuing, and the whole reason a retry is safe.
    $fields['draft_id'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Document id at the API'));

    // The draft's identity at the API: a create repeated under it answers
    // with the same draft. Fixed when the record is created, so it does not
    // change with the site's address.
    $fields['external_reference'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('External reference'))
      ->setSetting('max_length', 128);

    $fields['document_type'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Document type'))
      ->setDescription(new TranslatableMarkup('The myDATA type, for example 2.1. Decided once, when the record is created.'))
      ->setSetting('max_length', 8);

    $fields['series_group'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Series group'))
      ->setDescription(new TranslatableMarkup('What the site said the order issues under (a journal, a conference), for choosing the series.'))
      ->setSetting('max_length', 128);

    $fields['gateway'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Payment gateway'))
      ->setSetting('max_length', 128);

    $fields['payment_method'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('AADE payment method'));

    $fields['series_id'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Series id at the API'));

    // The document a credit note cancels.
    $fields['credits'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Credits'))
      ->setSetting('target_type', 'timologise_invoice');

    $fields['mark'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('ΜΑΡΚ'))
      ->setSetting('max_length', 32);

    $fields['document_number'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Number'))
      ->setSetting('max_length', 64);

    $fields['uid_code'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('UID'))
      ->setSetting('max_length', 64);

    $fields['authentication_code'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Authentication code'))
      ->setSetting('max_length', 128);

    $fields['qr_url'] = BaseFieldDefinition::create('uri')
      ->setLabel(new TranslatableMarkup('QR URL'));

    // The document's public address, asked for once it is issued.
    $fields['share_url'] = BaseFieldDefinition::create('uri')
      ->setLabel(new TranslatableMarkup('Document URL'));

    $fields['pdf_url'] = BaseFieldDefinition::create('uri')
      ->setLabel(new TranslatableMarkup('PDF URL'));

    $fields['issued'] = BaseFieldDefinition::create('timestamp')
      ->setLabel(new TranslatableMarkup('Issued'));

    // AADE's or the instance's own sentence, kept verbatim. It is written for
    // the person doing the invoicing, and paraphrasing loses the only
    // description of the problem anybody is going to get.
    $fields['failure'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Last failure'));

    $fields['error_code'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Last error code'))
      ->setSetting('max_length', 64);

    $fields['needs_attention'] = BaseFieldDefinition::create('boolean')
      ->setLabel(new TranslatableMarkup('Needs attention'))
      ->setDefaultValue(FALSE);

    // The host's own count of runs, for the retry schedule.
    $fields['attempts'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Attempts'))
      ->setDefaultValue(0);

    // Business-side refusals in a row, counted by the library.
    $fields['blocked_attempts'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Business-side refusals in a row'))
      ->setDefaultValue(0);

    $fields['retry_after'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Seconds the instance asked to wait'));

    // A credit note draft has been edited down to what is credited.
    $fields['shaped'] = BaseFieldDefinition::create('boolean')
      ->setLabel(new TranslatableMarkup('Shaped'))
      ->setDefaultValue(FALSE);

    // When cron should queue it again. Empty: nothing scheduled.
    $fields['next_attempt'] = BaseFieldDefinition::create('timestamp')
      ->setLabel(new TranslatableMarkup('Next attempt'));

    $fields['queued'] = BaseFieldDefinition::create('boolean')
      ->setLabel(new TranslatableMarkup('In the queue'))
      ->setDefaultValue(FALSE);

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Created'));

    $fields['changed'] = BaseFieldDefinition::create('changed')
      ->setLabel(new TranslatableMarkup('Changed'));

    return $fields;
  }

  /**
   * The library's record, as this entity holds it.
   */
  public function toRecord(): DocumentRecord {
    return new DocumentRecord(
      $this->getKey(),
      $this->getDocumentType(),
      RecordState::tryFrom($this->getState()) ?? RecordState::Pending,
      $this->getDraftId(),
      $this->getMark(),
      $this->getNumber(),
      $this->getShareUrl(),
      $this->getFailure(),
      $this->intOf('attempts') ?? 0,
      $this->intOf('retry_after'),
      (bool) $this->get('shaped')->value,
      $this->intOf('blocked_attempts') ?? 0,
    );
  }

  /**
   * Takes over what the library recorded. Does not save.
   *
   * @return $this
   */
  public function applyRecord(DocumentRecord $record): static {
    $this->set('state', $record->state->value);
    $this->set('draft_id', $record->draftId);
    $this->set('mark', $record->mark);
    $this->set('document_number', $record->number);
    $this->set('failure', $record->failure);
    $this->set('retry_after', $record->retryAfter);
    $this->set('shaped', $record->shaped);
    $this->set('blocked_attempts', $record->blockedAttempts);

    if ($record->url !== NULL) {
      $this->set('share_url', $record->url);
    }

    return $this;
  }

  /**
   * The order this document is for.
   */
  public function getOrderId(): ?int {
    // target_id is declared as a string, so an unset reference reads as an
    // empty one rather than as null.
    $value = (string) $this->get('order_id')->target_id;

    return $value === '' ? NULL : (int) $value;
  }

  /**
   * Which document of the order this is: "invoice" or "credit".
   */
  public function getKey(): string {
    return (string) ($this->get('record_key')->value ?? self::KEY_INVOICE);
  }

  /**
   * Whether this is a credit note.
   */
  public function isCreditNote(): bool {
    return $this->getKey() === self::KEY_CREDIT;
  }

  /**
   * Where this document has got to: one of the state constants.
   */
  public function getState(): string {
    return (string) $this->get('state')->value;
  }

  /**
   * The myDATA document type.
   */
  public function getDocumentType(): string {
    return (string) $this->get('document_type')->value;
  }

  /**
   * The document id at the API, once a draft exists.
   */
  public function getDraftId(): ?int {
    return $this->intOf('draft_id');
  }

  /**
   * The ΜΑΡΚ, once AADE has given one.
   */
  public function getMark(): ?string {
    return $this->stringOf('mark');
  }

  /**
   * The number timologise.online gave it (series and number, e.g. "A-12").
   */
  public function getNumber(): ?string {
    return $this->stringOf('document_number');
  }

  /**
   * AADE's QR URL, what the printed document's QR code encodes.
   */
  public function getQrUrl(): ?string {
    return $this->stringOf('qr_url');
  }

  /**
   * The document's public address on timologise.online.
   */
  public function getShareUrl(): ?string {
    return $this->stringOf('share_url');
  }

  /**
   * The document's PDF on timologise.online.
   */
  public function getPdfUrl(): ?string {
    return $this->stringOf('pdf_url');
  }

  /**
   * The AADE payment method it was issued with.
   */
  public function getPaymentMethod(): ?int {
    return $this->intOf('payment_method');
  }

  /**
   * When AADE accepted it, as a timestamp.
   */
  public function getIssuedTime(): ?int {
    return $this->intOf('issued');
  }

  /**
   * Why it is not finished, verbatim.
   */
  public function getFailure(): ?string {
    return $this->stringOf('failure');
  }

  /**
   * Whether AADE has accepted this document.
   */
  public function isIssued(): bool {
    return $this->getState() === self::ISSUED;
  }

  /**
   * Whether a person has to act before it can finish.
   */
  public function needsAttention(): bool {
    return (bool) $this->get('needs_attention')->value;
  }

  /**
   * Whether the details read after issuing (QR URL, link) are all here.
   */
  public function hasDetails(): bool {
    return $this->getQrUrl() !== NULL && $this->getPdfUrl() !== NULL;
  }

  /**
   * An integer field, or NULL when empty.
   */
  protected function intOf(string $field): ?int {
    $value = $this->get($field)->value;

    return $value === NULL || $value === '' ? NULL : (int) $value;
  }

  /**
   * A string field, or NULL when empty.
   */
  protected function stringOf(string $field): ?string {
    $value = $this->get($field)->value;

    return is_string($value) && $value !== '' ? $value : NULL;
  }

}
