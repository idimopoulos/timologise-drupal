<?php

declare(strict_types=1);

namespace Drupal\timologise\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\timologise\TimologiseInvoiceListBuilder;

/**
 * What became of one document for one order.
 *
 * Its own entity rather than fields on the order because an order accumulates
 * documents over its life — an invoice, then a credit note when something is
 * refunded, then another for a second partial refund — and a set of fields
 * holds one.
 *
 * The draft id is the reason this is written before anything is issued. It is
 * the API's idempotency key: a worker that dies mid-issue retries against the
 * same draft and is answered with the ΜΑΡΚ already assigned, rather than
 * transmitting a second document and burning a number that Greek law does not
 * allow to be reused.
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
   * Enqueued; nothing has been sent.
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
   * Refused for a reason retrying will not fix.
   */
  public const FAILED = 'failed';

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['order_id'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(new TranslatableMarkup('Order'))
      ->setSetting('target_type', 'commerce_order')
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
        self::ISSUED => 'Issued',
        self::FAILED => 'Failed',
      ])
      ->setDefaultValue(self::PENDING)
      ->setRequired(TRUE);

    // Written before issuing, and the whole reason a retry is safe.
    $fields['draft_id'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Draft id at the API'));

    $fields['document_type'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Document type'))
      ->setDescription(new TranslatableMarkup('The myDATA type this was issued under, for example 1.1.'))
      ->setSetting('max_length', 8);

    $fields['series_id'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Series id at the API'));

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

    // The document's public address. Minted on request rather than at issue
    // time, so a document nobody has been shown has no address at all.
    $fields['share_url'] = BaseFieldDefinition::create('uri')
      ->setLabel(new TranslatableMarkup('Document URL'));

    // AADE's own sentence, kept verbatim. It is written for the person doing
    // the invoicing, and paraphrasing loses the only description of the
    // problem anybody is going to get.
    $fields['failure'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Last failure'));

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Created'));

    $fields['changed'] = BaseFieldDefinition::create('changed')
      ->setLabel(new TranslatableMarkup('Changed'));

    return $fields;
  }

  /**
   * The order this document is for.
   *
   * @return int|null
   *   The order id.
   */
  public function getOrderId(): ?int {
    // target_id is declared as a string, so an unset reference reads as an
    // empty one rather than as null.
    $value = (string) $this->get('order_id')->target_id;

    return $value === '' ? NULL : (int) $value;
  }

  /**
   * Where this document has got to.
   *
   * @return string
   *   One of the state constants.
   */
  public function getState(): string {
    return (string) $this->get('state')->value;
  }

  /**
   * The draft id at the API, once one exists.
   *
   * @return int|null
   *   The draft id.
   */
  public function getDraftId(): ?int {
    $value = $this->get('draft_id')->value;

    return $value === NULL || $value === '' ? NULL : (int) $value;
  }

  /**
   * The ΜΑΡΚ, once AADE has given one.
   *
   * @return string|null
   *   The ΜΑΡΚ.
   */
  public function getMark(): ?string {
    $value = $this->get('mark')->value;

    return is_string($value) && $value !== '' ? $value : NULL;
  }

  /**
   * Whether AADE has accepted this document.
   *
   * @return bool
   *   TRUE when it carries a ΜΑΡΚ.
   */
  public function isIssued(): bool {
    return $this->getState() === self::ISSUED;
  }

  /**
   * Records that a draft now exists at the API.
   *
   * @param int $draftId
   *   The draft id.
   *
   * @return $this
   *   This document.
   */
  public function recordDraft(int $draftId): static {
    $this->set('draft_id', $draftId);
    $this->set('state', self::DRAFTED);
    $this->set('failure', NULL);

    return $this;
  }

  /**
   * Records what AADE returned.
   *
   * @param array $document
   *   The issued document as the API describes it.
   *
   * @return $this
   *   This document.
   */

  /**
   * Records the public address the document was given.
   *
   * @param string $url
   *   The address.
   *
   * @return $this
   *   This document.
   */
  public function recordShareUrl(string $url): static {
    $this->set('share_url', $url);

    return $this;
  }

  /**
   * The document's public address, once one has been minted.
   *
   * @return string|null
   *   The address.
   */
  public function getShareUrl(): ?string {
    $value = $this->get('share_url')->value;

    return is_string($value) && $value !== '' ? $value : NULL;
  }

  /**
   * Records what AADE returned.
   *
   * @param array $document
   *   The issued document as the API describes it.
   *
   * @return $this
   *   This document.
   */
  public function recordIssued(array $document): static {
    $this->set('state', self::ISSUED);
    $this->set('mark', $document['mark'] ?? NULL);
    $this->set('document_number', $document['number'] ?? NULL);
    $this->set('uid_code', $document['uid'] ?? NULL);
    $this->set('authentication_code', $document['authentication_code'] ?? NULL);
    $this->set('qr_url', $document['qr_url'] ?? NULL);
    $this->set('failure', NULL);

    return $this;
  }

  /**
   * Records why it could not be issued.
   *
   * @param string $reason
   *   AADE's own words, kept verbatim.
   * @param bool $terminal
   *   Whether retrying is pointless.
   *
   * @return $this
   *   This document.
   */
  public function recordFailure(string $reason, bool $terminal): static {
    $this->set('failure', $reason);

    // A retryable failure keeps whatever state it had: a draft that exists
    // still exists, and the next attempt resumes from it rather than starting
    // over and leaving a spare draft behind.
    if ($terminal) {
      $this->set('state', self::FAILED);
    }

    return $this;
  }

}
