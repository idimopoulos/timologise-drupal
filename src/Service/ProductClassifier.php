<?php

declare(strict_types=1);

namespace Drupal\timologise\Service;

use Drupal\commerce_order\Entity\OrderInterface;
use Drupal\commerce_order\Entity\OrderItemInterface;
use Drupal\commerce_product\Entity\ProductVariationInterface;
use Drupal\commerce_product\Entity\ProductVariationTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Whether what is being sold is goods or services.
 *
 * Nothing in a Commerce product says which, and it is a tax distinction rather
 * than a physical one — a downloadable file is a service, a printed book is
 * goods. So it is configured on the variation type, where most shops need to
 * set it once and never think about it again.
 */
class ProductClassifier {

  public const GOODS = 'goods';
  public const SERVICES = 'services';

  public function __construct(protected EntityTypeManagerInterface $entityTypeManager) {}

  /**
   * Whether any line in the order is goods.
   *
   * "Any", not "all": a mixed order takes the goods-family document type,
   * because that is the type AADE permits to carry both.
   *
   * @param \Drupal\commerce_order\Entity\OrderInterface $order
   *   The order.
   *
   * @return bool
   *   TRUE when at least one line is goods.
   */
  public function orderContainsGoods(OrderInterface $order): bool {
    $items = $order->getItems();

    // An order with nothing in it is a bug upstream rather than a sale of
    // services, and goods is the answer every other default here gives — the
    // document type it produces admits service lines too, so guessing this way
    // never narrows what can be issued.
    if ($items === []) {
      return TRUE;
    }

    foreach ($items as $item) {
      if ($this->isGoods($item)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Whether one order item is goods.
   *
   * Defaults to goods for anything unconfigured. A shop that never touches the
   * setting sells goods, which is the common case, and the failure mode of
   * guessing wrong here is a document type that admits more rather than less.
   *
   * @param \Drupal\commerce_order\Entity\OrderItemInterface $item
   *   The order item.
   *
   * @return bool
   *   TRUE when the item is goods.
   */
  public function isGoods(OrderItemInterface $item): bool {
    return $this->natureOf($item) === self::GOODS;
  }

  /**
   * What an order item sells.
   *
   * @param \Drupal\commerce_order\Entity\OrderItemInterface $item
   *   The order item.
   *
   * @return string
   *   Either goods or services.
   */
  public function natureOf(OrderItemInterface $item): string {
    $purchased = $item->getPurchasedEntity();

    if (!$purchased instanceof ProductVariationInterface) {
      // A custom line item with nothing behind it: a delivery charge, a
      // handling fee. Goods, because that is what the surrounding order most
      // likely is, and because it never narrows the document type.
      return self::GOODS;
    }

    // The variation's own answer wins where it gives one. Almost always empty:
    // the type is where a shop sets this once.
    if ($purchased->hasField('timologise_nature')) {
      $override = $purchased->get('timologise_nature')->value;

      if ($override === self::SERVICES || $override === self::GOODS) {
        return $override;
      }
    }

    $type = $this->entityTypeManager
      ->getStorage('commerce_product_variation_type')
      ->load($purchased->bundle());

    // Narrowed rather than trusted: load() is typed as returning the generic
    // entity interface, and third-party settings live on the config entity.
    if (!$type instanceof ProductVariationTypeInterface) {
      return self::GOODS;
    }

    $nature = $type->getThirdPartySetting('timologise', 'nature', self::GOODS);

    return $nature === self::SERVICES ? self::SERVICES : self::GOODS;
  }

}
