<?php

declare(strict_types=1);

namespace Drupal\timologise\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\timologise\Entity\TimologiseInvoice;
use Drupal\timologise\Service\OrderDocuments;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Admin actions on a document.
 */
class DocumentController extends ControllerBase {

  public function __construct(protected OrderDocuments $documents) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static($container->get('timologise.order_documents'));
  }

  /**
   * Queues a document again, from the start of where it stopped.
   *
   * Safe for any state: an issued document comes back untouched, a held one
   * is collected, a refused one is issued again (picking up a correction made
   * on timologise.online).
   */
  public function retry(TimologiseInvoice $timologise_invoice): RedirectResponse {
    $this->documents->retry($timologise_invoice);
    $this->messenger()->addStatus($this->t('Queued the document of order @order again. It runs with the next cron.', [
      '@order' => $timologise_invoice->getOrderId(),
    ]));

    return new RedirectResponse(Url::fromRoute('entity.timologise_invoice.collection')->toString());
  }

}
