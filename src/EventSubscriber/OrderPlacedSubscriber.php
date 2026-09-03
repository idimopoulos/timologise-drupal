<?php

declare(strict_types=1);

namespace Drupal\timologise\EventSubscriber;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\state_machine\Event\WorkflowTransitionEvent;
use Drupal\timologise\Service\InstanceRepository;
use Drupal\timologise\Service\IssuePolicy;
use Drupal\timologise\Service\OrderIssuer;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Queues a document when an order reaches the configured transition.
 *
 * Greek law requires the document at the time of supply, which for a shop is
 * checkout completion — so 'place' is the default, and the settings form says
 * as much rather than presenting it as a preference.
 *
 * Nothing is issued in this request. The record is created and an item queued;
 * the worker does the talking.
 */
class OrderPlacedSubscriber implements EventSubscriberInterface {

  public function __construct(
    protected OrderIssuer $issuer,
    protected InstanceRepository $instances,
    protected QueueFactory $queueFactory,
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
      'commerce_order.[order_type].place.post_transition' => ['onTransition'],
    ];
  }

  /**
   * Queues the order's document.
   *
   * @param \Drupal\state_machine\Event\WorkflowTransitionEvent $event
   *   The transition.
   */
  public function onTransition(WorkflowTransitionEvent $event): void {
    $order = $event->getEntity();

    if (!$order instanceof OrderInterface) {
      return;
    }

    $store = $order->getStore();
    $instance = $store === NULL ? NULL : $this->instances->forStore($store);

    if ($instance === NULL) {
      return;
    }

    // Bank transfer and cash on delivery leave a real order the moment
    // checkout completes. A card order does not exist until the money clears,
    // and is issued by the payment hook instead.
    if ($this->policy->forOrder($order, $instance->getIssueOn()) !== IssuePolicy::ON_PLACE) {
      return;
    }

    $record = $this->issuer->recordFor($order);

    if ($record === NULL) {
      return;
    }

    $this->queueFactory->get('timologise_issue')->createItem([
      'record_id' => $record->id(),
    ]);
  }

}
