<?php

declare(strict_types=1);

namespace Drupal\Tests\timologise\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\timologise\Service\DocumentType;
use Drupal\timologise\Service\DocumentTypeResolver;
use Drupal\timologise\Service\EuVatTerritory;
use Drupal\timologise\Service\ProductClassifier;

/**
 * The table from PLAN.md, under test as a table.
 *
 * A unit test on purpose: this is the one decision in the module that cannot be
 * corrected afterwards — a transmitted document is immutable at AADE, and the
 * wrong type can only be credited, never amended — so the rule is worth testing
 * exhaustively and without a database in the way.
 *
 * @group timologise
 *
 * @coversDefaultClass \Drupal\timologise\Service\DocumentTypeResolver
 */
class DocumentTypeResolverTest extends UnitTestCase {

  /**
   * The resolver under test.
   *
   * @var \Drupal\timologise\Service\DocumentTypeResolver
   */
  protected DocumentTypeResolver $resolver;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->resolver = new DocumentTypeResolver(
      new EuVatTerritory(),
      $this->createMock(ProductClassifier::class),
    );
  }

  /**
   * Every row of the resolution table.
   *
   * @return array
   *   Each case a ΑΦΜ, a country, whether goods are present, and the expected
   *   document type.
   */
  public static function tableProvider(): array {
    return [
      'Greek business, goods' => ['094123456', 'GR', TRUE, DocumentType::SALES_INVOICE],
      'Greek business, services' => ['094123456', 'GR', FALSE, DocumentType::SERVICE_INVOICE],
      'EU business, goods' => ['DE123456789', 'DE', TRUE, DocumentType::SALES_INTRA_COMMUNITY],
      'EU business, services' => ['DE123456789', 'DE', FALSE, DocumentType::SERVICE_INTRA_COMMUNITY],
      'third country business, goods' => ['CHE123', 'CH', TRUE, DocumentType::SALES_THIRD_COUNTRY],
      'third country business, services' => ['CHE123', 'CH', FALSE, DocumentType::SERVICE_THIRD_COUNTRY],
      'consumer at home, goods' => [NULL, 'GR', TRUE, DocumentType::RETAIL_RECEIPT],
      'consumer at home, services' => [NULL, 'GR', FALSE, DocumentType::RETAIL_SERVICE_RECEIPT],
      'consumer in the EU, goods' => [NULL, 'DE', TRUE, DocumentType::RETAIL_RECEIPT],
      'consumer abroad, services' => [NULL, 'US', FALSE, DocumentType::RETAIL_SERVICE_RECEIPT],
    ];
  }

  /**
   * @covers ::resolve
   *
   * @dataProvider tableProvider
   */
  public function testTheTableResolvesAsPlanned(?string $vat, string $country, bool $goods, string $expected): void {
    $this->assertSame($expected, $this->resolver->resolve($vat, $country, $goods));
  }

  /**
   * A ΑΦΜ of spaces is not a ΑΦΜ.
   *
   * @covers ::resolve
   */
  public function testEmptyVatNumberIsTreatedAsRetail(): void {
    foreach ([NULL, '', '   '] as $given) {
      $this->assertSame(
        DocumentType::RETAIL_RECEIPT,
        $this->resolver->resolve($given, 'GR', TRUE),
        var_export($given, TRUE),
      );
    }
  }

  /**
   * A mixed order takes the goods type.
   *
   * That is the one AADE permits to admit both.
   *
   * @covers ::resolve
   */
  public function testMixedOrderTakesTheGoodsFamilyType(): void {
    // The classifier answers "does this contain any goods", so a mixed order
    // reaches resolve() as TRUE. The service types would reject the goods
    // lines; the sales types carry service lines happily.
    $this->assertSame(DocumentType::SALES_INVOICE, $this->resolver->resolve('094123456', 'GR', TRUE));
    $this->assertSame(DocumentType::SALES_INTRA_COMMUNITY, $this->resolver->resolve('DE1', 'DE', TRUE));
  }

  /**
   * Country codes arrive from Commerce in whatever case the address carries.
   *
   * @covers ::resolve
   */
  public function testTheCountryComparisonIsNotCaseSensitive(): void {
    $this->assertSame(DocumentType::SALES_INVOICE, $this->resolver->resolve('094123456', 'gr', TRUE));
    $this->assertSame(DocumentType::SALES_INTRA_COMMUNITY, $this->resolver->resolve('DE1', 'de', TRUE));
  }

  /**
   * The Isle of Man uses GB VAT and is a third country since Brexit.
   *
   * Commerce's own european_union_vat plugin lists it, because that list
   * answers which numbers look like EU VAT numbers. Reusing it here would
   * report a sale to the Isle of Man as an intra-community supply.
   *
   * @covers ::resolve
   */
  public function testIsleOfManIsThirdCountry(): void {
    $this->assertSame(
      DocumentType::SALES_THIRD_COUNTRY,
      $this->resolver->resolve('GB123', 'IM', TRUE),
    );
  }

  /**
   * Monaco is treated as France for VAT, which is the question being asked.
   *
   * @covers ::resolve
   */
  public function testMonacoCountsAsInsideTheVatTerritory(): void {
    $this->assertSame(
      DocumentType::SALES_INTRA_COMMUNITY,
      $this->resolver->resolve('FR123', 'MC', TRUE),
    );
  }

  /**
   * The United Kingdom left, and Croatia joined.
   *
   * @covers ::resolve
   */
  public function testTheMemberListIsCurrent(): void {
    $this->assertSame(
      DocumentType::SALES_THIRD_COUNTRY,
      $this->resolver->resolve('GB123', 'GB', TRUE),
      'The United Kingdom is a third country.',
    );
    $this->assertSame(
      DocumentType::SALES_INTRA_COMMUNITY,
      $this->resolver->resolve('HR123', 'HR', TRUE),
      'Croatia is a member state.',
    );
  }

  /**
   * Every type the resolver can produce must be mappable in the settings form.
   */
  public function testEveryResolvableTypeIsOfferedForMapping(): void {
    $offered = DocumentType::all();

    foreach (self::tableProvider() as $case) {
      $this->assertContains($case[3], $offered);
    }
  }

  /**
   * A refund answers its original in kind.
   */
  public function testCreditNoteMatchesTheDocumentItAnswers(): void {
    $this->assertSame(DocumentType::CREDIT_NOTE, DocumentType::creditNoteFor(DocumentType::SALES_INVOICE));
    $this->assertSame(DocumentType::CREDIT_NOTE, DocumentType::creditNoteFor(DocumentType::SERVICE_INTRA_COMMUNITY));
    $this->assertSame(DocumentType::RETAIL_CREDIT_NOTE, DocumentType::creditNoteFor(DocumentType::RETAIL_RECEIPT));
    $this->assertSame(DocumentType::RETAIL_CREDIT_NOTE, DocumentType::creditNoteFor(DocumentType::RETAIL_SERVICE_RECEIPT));
  }

}
