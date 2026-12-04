<?php

declare(strict_types=1);

namespace Drupal\timologise\EventSubscriber;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\state_machine\Event\WorkflowTransitionEvent;
use Drupal\timologise\Service\InstanceRepository;
use Drupal\timologise\Service\IssuePolicy;
use Drupal\timologise\Service\OrderDocuments;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Queues a document at checkout completion, when the module issues by itself.
 *
 * Only for a business set to issue automatically; a site that decides the
 * moment itself (journal9) turns that off and calls issueFor(). Greek law
 * wants the document at the time of the transaction, which for bank transfer
 * is checkout completion; a gateway set to wait for the payment is issued by
 * the payment hook instead.
 */
class OrderPlacedSubscriber implements EventSubscriberInterface {

  public function __construct(
    protected OrderDocuments $documents,
    protected InstanceRepository $instances,
    protected IssuePolicy $policy,
  ) {}

  /**
   * {@inheritdoc}
   *
   * @return array
   *   The subscribed events.
   */
  public static function getSubscribedEvents(): array {
    return [
      'commerce_order.place.post_transition' => ['onTransition'],
    ];
  }

  /**
   * Queues the order's document.
   */
  public function onTransition(WorkflowTransitionEvent $event): void {
    $order = $event->getEntity();

    if (!$order instanceof OrderInterface) {
      return;
    }

    $store = $order->getStore();
    $instance = $store === NULL ? NULL : $this->instances->forStore($store);

    if ($instance === NULL || !$instance->issuesAutomatically()) {
      return;
    }

    if ($this->policy->forOrder($order, $instance->getIssueOn()) !== IssuePolicy::ON_PLACE) {
      return;
    }

    $this->documents->issueFor($order);
  }

}
