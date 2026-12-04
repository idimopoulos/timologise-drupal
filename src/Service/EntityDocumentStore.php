<?php

declare(strict_types=1);

namespace Drupal\timologise\Service;

use Drupal\timologise\Entity\TimologiseInvoice;
use TimologiseOnline\Issue\DocumentRecord;
use TimologiseOnline\Issue\DocumentStore;

/**
 * The library's DocumentStore over one timologise_invoice entity.
 *
 * Save() writes the entity at once: the library saves the draft id before it
 * issues, and that write has to be durable when it returns.
 */
final class EntityDocumentStore implements DocumentStore {

  public function __construct(private readonly TimologiseInvoice $entity) {}

  /**
   * {@inheritdoc}
   */
  public function save(DocumentRecord $record): void {
    $this->entity->applyRecord($record)->save();
  }

}
