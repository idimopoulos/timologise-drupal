<?php

declare(strict_types=1);

namespace Drupal\Tests\timologise\Kernel;

use Drupal\timologise\Entity\TimologiseInvoice;
use Drupal\timologise\Event\DocumentEvent;
use Drupal\timologise\Service\OrderDocuments;
use TimologiseOnline\Testing\Scenario;

/**
 * Issuing through the library's protocol, against the library's fake.
 *
 * One test per answer the instance can give: transmitted, held then
 * collected, failed in transmission then retransmitted, refused, busy or
 * rate-limited, refused on the business's side (three times, then Failed),
 * and unreachable. What matters in each is the next call and that nothing is
 * issued twice: Greek numbering is gapless, so a second transmission spends a
 * number nobody can reuse.
 *
 * @group timologise
 */
class OrderDocumentsTest extends TimologiseKernelTestBase {

  /**
   * Events dispatched, as "name:record id".
   *
   * @var string[]
   */
  protected array $events = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $dispatcher = $this->container->get('event_dispatcher');

    foreach ([DocumentEvent::ISSUED, DocumentEvent::NEEDS_ATTENTION] as $name) {
      $dispatcher->addListener($name, function (DocumentEvent $event) use ($name): void {
        $this->events[] = $name . ':' . $event->getRecord()->id();
      });
    }
  }

  /**
   * IssueFor() only records and queues: nothing reaches the API.
   */
  public function testIssueForQueuesWithoutCallingTheApi(): void {
    $order = $this->order();
    $record = $this->documents()->issueFor($order, 'journal-a');

    $this->assertInstanceOf(TimologiseInvoice::class, $record);
    $this->assertSame(TimologiseInvoice::PENDING, $record->getState());
    $this->assertSame('11.2', $record->getDocumentType());
    $this->assertSame('journal-a', $record->get('series_group')->value);
    $this->assertSame('drupal:acme:order-' . $order->id(), $record->get('external_reference')->value);
    $this->assertTrue((bool) $record->get('queued')->value);
    $this->assertSame(1, $this->container->get('queue')->get(OrderDocuments::QUEUE)->numberOfItems());
    $this->assertSame([], $this->fake->callLog());

    // Asking again is answered with the same record.
    $this->assertSame($record->id(), $this->documents()->issueFor($order)?->id());
    $this->assertSame($record->id(), $this->documents()->invoiceOf($order)?->id());
  }

  /**
   * A store no business claims issues nothing.
   */
  public function testUnclaimedStoreIssuesNothing(): void {
    $this->instance->set('stores', [])->save();

    $this->assertNull($this->documents()->issueFor($this->order()));
  }

  /**
   * Transmitted: the record keeps what timologise assigned.
   */
  public function testTransmittedStoresNumberMarkAndLinks(): void {
    $record = $this->documents()->issueFor($this->order());
    $outcome = $this->step($record);

    $this->assertTrue($outcome?->isIssued());
    $record = $this->reload($record);
    $this->assertSame(TimologiseInvoice::ISSUED, $record->getState());
    $this->assertSame('APY-1', $record->getNumber());
    $this->assertNotNull($record->getMark());
    $this->assertStringContainsString('TimologioQR', (string) $record->getQrUrl());
    $this->assertNotNull($record->getShareUrl());
    $this->assertNotNull($record->getPdfUrl());
    $this->assertNotNull($record->getIssuedTime());
    $this->assertFalse($record->needsAttention());
    $this->assertTrue($record->get('next_attempt')->isEmpty());
    $this->assertSame(['timologise.document_issued:' . $record->id()], $this->events);

    // Draft, issue, then the details: never two drafts, never two issues.
    $id = $record->getDraftId();
    $calls = $this->fake->callLog();
    $this->assertSame([
      'POST /invoices',
      "POST /invoices/$id/issue",
      "GET /invoices/$id",
      "POST /invoices/$id/link",
    ], $this->fake->callLog());

    // Another run changes nothing and calls nothing.
    $this->step($record);
    $this->assertEquals($calls, $this->fake->callLog());
    $this->assertCount(1, $this->fake->documents());
  }

  /**
   * The minimum cutover's lines: net of the included 24%, classified by type.
   */
  public function testReceiptLineReproducesJournal9(): void {
    $record = $this->documents()->issueFor($this->order());
    $this->step($record);
    $document = $this->remote($record);

    $this->assertSame('11.2', $document['invoice_type']);
    $this->assertNull($document['customer_id']);
    $this->assertSame('120.97', $document['net_value']);
    $this->assertSame('150.00', $document['total_value']);
    $this->assertSame('drupal:acme:order-' . $record->getOrderId(), $document['external_reference']);
    $line = $document['lines'][0];
    $this->assertSame(1, $line['vat_category']);
    $this->assertArrayNotHasKey('vat_exemption_category', $line);
    $this->assertSame('E3_561_003', $line['income_classification_type']);
    $this->assertSame('category1_3', $line['income_classification_category']);
    $this->assertSame(1, $line['measurement_unit']);
  }

  /**
   * A placeholder VAT number is sent as none, with a reference (TIM-264).
   *
   * 000000000 is shared by every institution whose country issues no number;
   * as a number it would make them one customer at the instance. Sent without
   * it and with a reference from the name and country, the same institution
   * is found again and another one is not.
   */
  public function testPlaceholderVatNumberIsSentAsReference(): void {
    $first = $this->documents()->issueFor($this->order('000000000', 'SA'));
    $this->assertTrue($this->step($first)?->isIssued());
    $again = $this->documents()->issueFor($this->order('N/A', 'SA'));
    $this->assertTrue($this->step($again)?->isIssued());

    $order = $this->order('000000000', 'SA');
    $profile = $order->getBillingProfile();
    $address = $profile->get('address')->first()->getValue();
    $profile->set('address', ['organization' => 'King Abdulaziz University'] + $address)->save();
    $other = $this->documents()->issueFor($order);
    $this->assertTrue($this->step($other)?->isIssued());

    $first = $this->remote($this->reload($first));
    $this->assertSame('2.3', $first['invoice_type']);
    $this->assertSame($first['customer_id'], $this->remote($this->reload($again))['customer_id']);
    $this->assertNotSame($first['customer_id'], $this->remote($this->reload($other))['customer_id']);

    // Two customers, neither with a number, each with its own reference.
    $customers = array_values($this->fake->customers());
    $this->assertCount(2, $customers);
    foreach ($customers as $customer) {
      $this->assertNull($customer['vat_number']);
      $this->assertStringStartsWith('drupal:', (string) $customer['reference']);
    }
    $this->assertNotSame($customers[0]['reference'], $customers[1]['reference']);
    $this->assertSame(['Πανεπιστήμιο Αιγαίου', 'King Abdulaziz University'], array_column($customers, 'name'));
  }

  /**
   * The second address line goes into the street, in limits (COSMOS-2161).
   *
   * It used to be sent as the street number, which the instance caps at 32
   * characters: a department or building name there made it refuse the
   * whole document.
   */
  public function testAddressFitsTheInstancesLimits(): void {
    $line1 = 'Faculty of Engineering and the Built Environment, University of the Witwatersrand Johannesburg';
    $line2 = 'School of Civil and Environmental Engineering, Private Bag 3, Wits 2050';
    $long = $this->order('000000000', 'ZA');
    $profile = $long->getBillingProfile();
    $address = $profile->get('address')->first()->getValue();
    $profile->set('address', [
      'organization' => 'Wits',
      'address_line1' => $line1,
      'address_line2' => $line2,
      'postal_code' => '2050',
      'locality' => 'Johannesburg',
    ] + $address)->save();
    $this->assertTrue($this->step($this->documents()->issueFor($long))?->isIssued());

    $short = $this->order('000000000', 'SA');
    $profile = $short->getBillingProfile();
    $address = $profile->get('address')->first()->getValue();
    $profile->set('address', [
      'organization' => 'KAU',
      'address_line1' => 'Abdullah Sulayman 1',
      'address_line2' => 'Building 4',
    ] + $address)->save();
    $this->assertTrue($this->step($this->documents()->issueFor($short))?->isIssued());

    $customers = array_column($this->fake->customers(), 'address', 'name');
    $wits = $customers['Wits'];
    $this->assertSame('', $wits['number']);
    $this->assertLessThanOrEqual(150, mb_strlen($wits['street']));
    $this->assertStringStartsWith($line1 . ', School of Civil', $wits['street']);
    $this->assertStringEndsNotWith(' ', $wits['street']);
    $this->assertSame('2050', $wits['postal_code']);
    $this->assertSame('Johannesburg', $wits['city']);
    $this->assertSame('Abdullah Sulayman 1, Building 4', $customers['KAU']['street']);
    $this->assertSame('', $customers['KAU']['number']);
  }

  /**
   * A real VAT number keeps today's behaviour: the instance's customer is used.
   */
  public function testRealVatNumberUsesTheInstancesCustomer(): void {
    $this->assertTrue($this->step($this->documents()->issueFor($this->order('12-3456789', 'US')))?->isIssued());

    $order = $this->order('12-3456789', 'US');
    $profile = $order->getBillingProfile();
    $address = $profile->get('address')->first()->getValue();
    $profile->set('address', ['organization' => 'Renamed Inc.'] + $address)->save();

    $this->assertTrue($this->step($this->documents()->issueFor($order))?->isIssued());
  }

  /**
   * Held: collected until the provider transmits it, never issued again.
   */
  public function testHeldIsCollectedNeverResent(): void {
    $this->fake->arm(Scenario::Held, collectAfter: 2);
    $record = $this->documents()->issueFor($this->order());

    $this->step($record);
    $record = $this->reload($record);
    $this->assertSame(TimologiseInvoice::HELD, $record->getState());
    $this->assertSame('APY-1', $record->getNumber());
    $this->assertNull($record->getMark());
    $this->assertFalse($record->needsAttention());
    $this->assertFalse($record->get('next_attempt')->isEmpty());

    $this->step($record);
    $this->assertSame(TimologiseInvoice::HELD, $this->reload($record)->getState());

    $this->step($record);
    $record = $this->reload($record);
    $this->assertTrue($record->isIssued());
    $this->assertSame('APY-1', $record->getNumber());

    $id = $record->getDraftId();
    $log = $this->fake->callLog();
    $this->assertCount(1, array_keys($log, "POST /invoices/$id/issue"));
    $this->assertCount(2, array_keys($log, "POST /invoices/$id/collect"));
  }

  /**
   * Transmission failed: retransmitted under the same number.
   */
  public function testTransmissionFailedIsRetransmitted(): void {
    $this->fake->arm(Scenario::TransmissionFailed);
    $record = $this->documents()->issueFor($this->order());

    $this->step($record);
    $record = $this->reload($record);
    $this->assertSame(TimologiseInvoice::UNSENT, $record->getState());
    $this->assertSame('APY-1', $record->getNumber());

    $this->step($record);
    $record = $this->reload($record);
    $this->assertTrue($record->isIssued());
    $this->assertSame('APY-1', $record->getNumber());
    $id = $record->getDraftId();
    $this->assertContains("POST /invoices/$id/retransmit", $this->fake->callLog());
    $this->assertCount(1, array_keys($this->fake->callLog(), "POST /invoices/$id/issue"));
  }

  /**
   * Refused: handed back for a person, not retried.
   */
  public function testRefusedIsLeftToSomebody(): void {
    $this->fake->arm(Scenario::Refused);
    $record = $this->documents()->issueFor($this->order());

    $this->step($record);
    $record = $this->reload($record);
    $this->assertSame(TimologiseInvoice::FAILED, $record->getState());
    $this->assertTrue($record->needsAttention());
    $this->assertSame('refused', $record->get('error_code')->value);
    $this->assertStringContainsString('Rule 102', (string) $record->getFailure());
    $this->assertTrue($record->get('next_attempt')->isEmpty());
    $this->assertSame(['timologise.document_needs_attention:' . $record->id()], $this->events);
  }

  /**
   * A busy series waits as long as the instance asked; so does a 429.
   */
  public function testSeriesBusyAndRateLimitWaitAsAsked(): void {
    $now = $this->container->get('datetime.time')->getRequestTime();
    $this->fake->arm(Scenario::SeriesBusy, retryAfter: 5);
    $record = $this->documents()->issueFor($this->order());

    $this->step($record);
    $record = $this->reload($record);
    $this->assertSame(TimologiseInvoice::DRAFTED, $record->getState());
    $this->assertNull($record->getNumber());
    $this->assertFalse($record->needsAttention());
    $this->assertEquals($now + 5, $record->get('next_attempt')->value);

    $this->fake->arm(Scenario::RateLimited);
    $this->step($record);
    $record = $this->reload($record);
    $this->assertSame(TimologiseInvoice::DRAFTED, $record->getState());
    $this->assertEquals($now + 60, $record->get('next_attempt')->value);

    $this->step($record);
    $this->assertTrue($this->reload($record)->isIssued());
    $this->assertCount(1, $this->fake->documents());
  }

  /**
   * Business-side refusals: waiting with attention, then Failed after three.
   */
  public function testBusinessSideRefusalStopsAfterTheLibrarysLimit(): void {
    $this->fake->arm(Scenario::NoLicence, times: PHP_INT_MAX);
    $record = $this->documents()->issueFor($this->order());

    foreach ([1, 2] as $refusal) {
      $this->step($record);
      $record = $this->reload($record);
      $this->assertSame(TimologiseInvoice::DRAFTED, $record->getState(), "Refusal $refusal keeps it waiting.");
      $this->assertTrue($record->needsAttention());
      $this->assertSame($refusal, (int) $record->get('blocked_attempts')->value);
      $this->assertFalse($record->get('next_attempt')->isEmpty());
    }

    $this->step($record);
    $record = $this->reload($record);
    $this->assertSame(TimologiseInvoice::FAILED, $record->getState());
    $this->assertSame('no_licence', $record->get('error_code')->value);
    $this->assertTrue($record->get('next_attempt')->isEmpty());

    // Fixed on timologise.online: a retry picks it up, on the same draft.
    $this->fake->clearScenarios();
    $this->documents()->retry($record);
    $this->assertTrue((bool) $this->reload($record)->get('queued')->value);
    $this->step($record);
    $record = $this->reload($record);
    $this->assertTrue($record->isIssued());
    $this->assertFalse($record->needsAttention());
    $this->assertCount(1, $this->fake->documents());
  }

  /**
   * Unreachable: nothing consumed, tried again a minute later.
   */
  public function testUnreachableWaitsAndResumes(): void {
    $now = $this->container->get('datetime.time')->getRequestTime();
    $this->fake->arm(Scenario::Unreachable, anyCall: TRUE);
    $record = $this->documents()->issueFor($this->order());

    $this->step($record);
    $record = $this->reload($record);
    $this->assertSame(TimologiseInvoice::PENDING, $record->getState());
    $this->assertNull($record->getDraftId());
    $this->assertSame('unreachable', $record->get('error_code')->value);
    $this->assertFalse($record->needsAttention());
    $this->assertEquals($now + 60, $record->get('next_attempt')->value);
    $this->assertSame([], $this->fake->documents());

    $this->step($record);
    $this->assertTrue($this->reload($record)->isIssued());
  }

  /**
   * The schedule backs off, then stops for a person after about two days.
   */
  public function testScheduleBacksOffThenStops(): void {
    $now = $this->container->get('datetime.time')->getRequestTime();
    $this->fake->arm(Scenario::Unreachable, times: PHP_INT_MAX, anyCall: TRUE);
    $record = $this->documents()->issueFor($this->order());

    foreach (OrderDocuments::SCHEDULE as $delay) {
      $this->step($record);
      $this->assertEquals($now + $delay, $this->reload($record)->get('next_attempt')->value);
    }

    $this->step($record);
    $this->assertEquals($now + 3600, $this->reload($record)->get('next_attempt')->value);

    $record = $this->reload($record);
    $record->set('attempts', OrderDocuments::MAX_ATTEMPTS - 1)->save();
    $this->step($record);
    $record = $this->reload($record);
    $this->assertTrue($record->needsAttention());
    $this->assertTrue($record->get('next_attempt')->isEmpty());
    $this->assertStringStartsWith('Stopped trying automatically', (string) $record->getFailure());
  }

  /**
   * Cron queues what is due, once; the worker runs it.
   */
  public function testCronQueuesDueRecordsOnce(): void {
    $record = $this->documents()->issueFor($this->order());
    $queue = $this->container->get('queue')->get(OrderDocuments::QUEUE);
    $queue->deleteQueue();
    $record = $this->reload($record);
    $record->set('queued', FALSE)->set('next_attempt', 1)->save();

    $this->assertSame(1, $this->documents()->queueDue());
    $this->assertSame(0, $this->documents()->queueDue(), 'A queued record is not queued twice.');
    $this->assertSame(1, $queue->numberOfItems());

    $this->container->get('cron')->run();
    $record = $this->reload($record);
    $this->assertTrue($record->isIssued());
    $this->assertFalse((bool) $record->get('queued')->value);
  }

  /**
   * No series for the type: Failed before anything is drafted.
   */
  public function testMissingSeriesStopsBeforeDrafting(): void {
    $this->instance->setSeriesMap([])->save();
    $record = $this->documents()->issueFor($this->order());

    $this->step($record);
    $record = $this->reload($record);
    $this->assertSame(TimologiseInvoice::FAILED, $record->getState());
    $this->assertTrue($record->needsAttention());
    $this->assertStringContainsString('No series is mapped for document type 11.2', (string) $record->getFailure());
    $this->assertSame([], $this->fake->callLog());
  }

  /**
   * The series is chosen by group and gateway, the most specific row winning.
   */
  public function testSeriesByGroupAndGateway(): void {
    $this->fake->reset([
      ['id' => 1, 'code' => 'APY', 'invoice_type' => '11.2'],
      ['id' => 2, 'code' => 'JA', 'invoice_type' => '11.2'],
      ['id' => 3, 'code' => 'JAB', 'invoice_type' => '11.2'],
    ]);
    $rows = [
      ['type' => '11.2', 'series_id' => 1],
      ['type' => '11.2', 'series_id' => 2, 'group' => 'journal-a'],
      ['type' => '11.2', 'series_id' => 3, 'group' => 'journal-a', 'gateway' => 'bank_transfer'],
    ];
    $this->instance->set('series', $rows)->save();

    $plain = $this->documents()->issueFor($this->order());
    $journal = $this->documents()->issueFor($this->order(), 'journal-a');
    $bank = $this->documents()->issueFor($this->order(), 'journal-a', 'bank_transfer');

    foreach ([$plain, $journal, $bank] as $record) {
      $this->step($record);
    }

    $this->assertSame('APY-1', $this->reload($plain)->getNumber());
    $this->assertSame('JA-1', $this->reload($journal)->getNumber());
    $this->assertSame('JAB-1', $this->reload($bank)->getNumber());
    $this->assertSame(3, (int) $this->reload($bank)->get('series_id')->value);
  }

  /**
   * A goods type with no VAT category takes the tax rate map, never a guess.
   */
  public function testGoodsTypesTakeTheTaxRateMap(): void {
    $this->container->set('timologise.document_type', $this->container->get('timologise.document_type.goods_aware'));
    $this->instance->setSeriesMap(['11.1' => $this->fake->seriesFor('11.1')])->save();

    $record = $this->documents()->issueFor($this->order());
    $this->assertSame('11.1', $record?->getDocumentType());
    $this->step($record);
    $record = $this->reload($record);
    $this->assertSame(TimologiseInvoice::FAILED, $record->getState());
    $this->assertStringContainsString('No myDATA VAT category is mapped for tax rate [standard_vat|default|24]', (string) $record->getFailure());
    $this->assertSame([], $this->fake->callLog());

    $this->instance->setVatCategories(['standard_vat|default|24' => 1])->save();
    $this->documents()->retry($record);
    $this->step($record);
    $record = $this->reload($record);
    $this->assertTrue($record->isIssued(), (string) $record->getFailure());
    $line = $this->remote($record)['lines'][0];
    $this->assertSame(1, $line['vat_category']);
    $this->assertSame('E3_561_003', $line['income_classification_type']);
    $this->assertSame('category1_1', $line['income_classification_category']);
  }

  /**
   * A credit note's series comes from the series resolver, by its own type.
   *
   * 11.4 against a receipt, under the original's group and gateway; with
   * nothing mapped for the credit type the instance's first series of it.
   */
  public function testCreditSeriesByGroupOrTheInstanceDefault(): void {
    $this->fake->reset([
      ['id' => 1, 'code' => 'APY', 'invoice_type' => '11.2'],
      ['id' => 2, 'code' => 'PLA', 'invoice_type' => '11.4'],
      ['id' => 3, 'code' => 'JPL', 'invoice_type' => '11.4'],
    ]);
    $this->instance->set('series', [
      ['type' => '11.2', 'series_id' => 1],
      ['type' => '11.4', 'series_id' => 3, 'group' => 'journal-a'],
    ])->save();

    $journal = $this->order();
    $plain = $this->order();
    $this->step($this->documents()->issueFor($journal, 'journal-a'));
    $this->step($this->documents()->issueFor($plain));

    $journalCredit = $this->documents()->creditFor($journal);
    $plainCredit = $this->documents()->creditFor($plain);
    $this->step($journalCredit);
    $this->step($plainCredit);

    $journalCredit = $this->reload($journalCredit);
    $this->assertSame('11.4', $journalCredit->getDocumentType());
    $this->assertSame('JPL-1', $journalCredit->getNumber(), (string) $journalCredit->getFailure());
    $this->assertSame(3, (int) $journalCredit->get('series_id')->value);

    $plainCredit = $this->reload($plainCredit);
    $this->assertSame('PLA-1', $plainCredit->getNumber(), 'None mapped: the instance\'s first 11.4 series.');
    $this->assertTrue($plainCredit->get('series_id')->isEmpty());
    $sent = [];

    foreach ($this->fake->calls() as $call) {
      if (str_ends_with($call['path'], '/credit')) {
        $sent[] = is_array($call['body']) ? ($call['body']['series_id'] ?? NULL) : NULL;
      }
    }

    $this->assertSame([3, NULL], $sent, 'The mapped series is sent; none when nothing is mapped.');
  }

}
