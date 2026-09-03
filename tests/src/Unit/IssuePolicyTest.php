<?php

declare(strict_types=1);

namespace Drupal\Tests\timologise\Unit;

use Drupal\Core\Config\Entity\ThirdPartySettingsInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\timologise\Service\IssuePolicy;

/**
 * When an order's document is owed.
 *
 * A property of how the customer paid. Bank transfer and cash on delivery
 * leave a real order at checkout completion, whatever the bank does later. A
 * card order is not an order until the money clears.
 *
 * @group timologise
 *
 * @coversDefaultClass \Drupal\timologise\Service\IssuePolicy
 */
class IssuePolicyTest extends UnitTestCase {

  /**
   * A gateway that answers with the given setting.
   *
   * @param string|null $setting
   *   What it says, or NULL for an order naming no gateway at all.
   *
   * @return object|null
   *   The gateway.
   */
  protected function gatewaySaying(?string $setting): ?object {
    if ($setting === NULL) {
      return NULL;
    }

    $gateway = $this->createMock(ThirdPartySettingsInterface::class);
    $gateway->method('getThirdPartySetting')->willReturn($setting);

    return $gateway;
  }

  /**
   * The policy under test.
   *
   * @return \Drupal\timologise\Service\IssuePolicy
   *   The policy.
   */
  protected function policy(): IssuePolicy {
    return new IssuePolicy($this->createMock(EntityTypeManagerInterface::class));
  }

  /**
   * @covers ::forGateway
   */
  public function testBankTransferIssuesAtCheckout(): void {
    $this->assertSame(
      IssuePolicy::ON_PLACE,
      $this->policy()->forGateway($this->gatewaySaying(IssuePolicy::ON_PLACE)),
    );
  }

  /**
   * @covers ::forGateway
   */
  public function testCardWaitsForThePayment(): void {
    $this->assertSame(
      IssuePolicy::ON_PAYMENT,
      $this->policy()->forGateway($this->gatewaySaying(IssuePolicy::ON_PAYMENT)),
    );
  }

  /**
   * An order naming no gateway has only one moment to be issued at.
   *
   * @covers ::forGateway
   */
  public function testOrderWithoutGatewayIssuesAtCheckout(): void {
    $this->assertSame(
      IssuePolicy::ON_PLACE,
      $this->policy()->forGateway($this->gatewaySaying(NULL), IssuePolicy::ON_PAYMENT),
    );
  }

  /**
   * Anything unrecognised falls back to issuing, never to silence.
   *
   * A setting nobody understands must not mean "issue nothing ever", which is
   * how a shop discovers a month later that it has invoiced none of its sales.
   *
   * @covers ::forGateway
   */
  public function testUnrecognisedSettingIssuesAtCheckout(): void {
    $this->assertSame(
      IssuePolicy::ON_PLACE,
      $this->policy()->forGateway($this->gatewaySaying('whenever')),
    );
  }

}
