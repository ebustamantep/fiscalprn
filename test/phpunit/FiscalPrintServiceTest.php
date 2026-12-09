<?php
/**
 * Integration tests for FiscalDocument and FiscalPrintService (BCV VEF conversion, S2 rounding, IGTF 199, Credit Notes, Z reports).
 */

require_once __DIR__.'/bootstrap_standalone.php';

if (!defined('NOLOGIN')) {
	define('NOLOGIN', 1);
}
if (!defined('NOCSRFCHECK')) {
	define('NOCSRFCHECK', 1);
}
if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', 1);
}
if (!defined('NOREQUIREHTML')) {
	define('NOREQUIREHTML', 1);
}

$__entryScript = realpath($_SERVER['SCRIPT_FILENAME'] ?? '');

$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SCRIPT_FILENAME'] = 'D:/laragon/www/fiscal/index.php';
$_SERVER['PHP_SELF'] = '/fiscal/index.php';

chdir('D:/laragon/www/fiscal');
require_once 'D:/laragon/www/fiscal/master.inc.php';
require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
require_once DOL_DOCUMENT_ROOT.'/custom/fiscalprn/class/fiscalterminal.class.php';

$docFile = DOL_DOCUMENT_ROOT.'/custom/fiscalprn/class/fiscaldocument.class.php';
$svcFile = DOL_DOCUMENT_ROOT.'/custom/fiscalprn/class/fiscalprintservice.class.php';
if (file_exists($docFile)) {
	require_once $docFile;
}
if (file_exists($svcFile)) {
	require_once $svcFile;
}

use PHPUnit\Framework\TestCase;

class FiscalPrintServiceTest extends TestCase
{
	/** @var DoliDB */
	private $db;

	/** @var User */
	private $user;

	/** @var FiscalTerminal */
	private $terminal;

	protected function setUp(): void
	{
		global $db, $user, $conf, $langs;
		$this->db = $db;
		$this->db->begin();

		$user = new User($this->db);
		$user->fetch(1);
		$user->loadRights();
		$this->user = $user;

		if (!is_object($langs)) {
			$langs = new Translate('', $conf);
		}
		$langs->setDefaultLang('es_ES');

		$this->terminal = new FiscalTerminal($this->db);
		$this->terminal->code = 'MOCK-SVC-'.uniqid();
		$this->terminal->label = 'Terminal Mock Service';
		$this->terminal->pos_terminal = '1';
		$this->terminal->transport_type = FiscalTerminal::TRANSPORT_MOCK;
		$this->terminal->printer_model = 'HKA80';
		$this->terminal->flag21 = '00';
		$this->terminal->flag50_igtf = 1;
		$this->terminal->expected_serial = 'Z7C5550001';
		$this->terminal->status = 1;
		$this->terminal->create($this->user);
	}

	protected function tearDown(): void
	{
		$this->db->rollback();
	}

	private function createTestInvoice(bool $inVef = false): Facture
	{
		$fac = new Facture($this->db);
		$fac->socid = 1;
		$fac->date = dol_now();
		$fac->type = Facture::TYPE_STANDARD;
		$fac->module_source = 'takepos';
		$fac->pos_source = '1';
		if ($inVef) {
			$fac->multicurrency_code = 'VEF';
			$fac->multicurrency_tx = 900.00;
		}
		$facId = $fac->create($this->user);
		$this->assertGreaterThan(0, $facId, 'Facture::create failed: '.$fac->error);

		// Line 1: Exempt 0% ($1.00)
		$fac->addline('Harina PAN 1 kg', 1.00, 1, 0.0, 0, 0, 0, 0, '', '', 0, 0, '', 'HT', 0, Product::TYPE_PRODUCT);
		// Line 2: Gravado 16% ($2.00 + $0.32 IVA)
		$fac->addline('Mayonesa Mavesa', 2.00, 1, 16.0, 0, 0, 0, 0, '', '', 0, 0, '', 'HT', 0, Product::TYPE_PRODUCT);

		$resVal = $fac->validate($this->user);
		$this->assertGreaterThan(0, $resVal, 'Facture::validate failed: '.$fac->error);
		$fac->fetch($facId);
		return $fac;
	}

	private function addInvoicePayment(Facture $fac, float $amountMainUsd, int $paiementId, int $bankAccountId): void
	{
		$pay = new Paiement($this->db);
		$pay->datepaye = dol_now();
		$pay->fk_account = $bankAccountId;
		$pay->paiementid = $paiementId;
		$pay->paiementcode = 'LIQ';
		if ($bankAccountId === 2 && strtoupper((string) $fac->multicurrency_code) === 'VEF' && (float) $fac->multicurrency_tx > 0) {
			$pay->multicurrency_amounts = array($fac->id => round($amountMainUsd * (float) $fac->multicurrency_tx, 2));
			$pay->multicurrency_code = array($fac->id => 'VEF');
			$pay->multicurrency_tx = array($fac->id => (float) $fac->multicurrency_tx);
		} else {
			$pay->amounts = array($fac->id => $amountMainUsd);
		}
		$payId = $pay->create($this->user, 1);
		$this->assertGreaterThan(0, $payId, 'Paiement::create failed: '.$pay->error);
		$bankLineId = $pay->addPaymentToBank($this->user, 'payment', '(CustomerInvoicePayment)', $bankAccountId, '', '');
		$this->assertGreaterThan(0, $bankLineId, 'Paiement::addPaymentToBank failed: '.$pay->error);
	}

	public function testResolveBolivarRateUsesInvoiceRateOrBcvMulticurrency(): void
	{
		$service = new FiscalPrintService($this->db);

		$facUsd = $this->createTestInvoice(false);
		$rateInfoUsd = $service->resolveBolivarRate($facUsd);
		$this->assertSame('VEF', $rateInfoUsd['code']);
		$this->assertGreaterThan(100.0, $rateInfoUsd['rate']); // BCV rate from llx_multicurrency_rate (936.9604)

		$facVef = $this->createTestInvoice(true);
		$rateInfoVef = $service->resolveBolivarRate($facVef);
		$this->assertSame('VEF', $rateInfoVef['code']);
		$this->assertEqualsWithDelta(900.00, $rateInfoVef['rate'], 0.001);
	}

	public function testPrintInvoiceAdjustsOneCentRoundingFromS2(): void
	{
		$fac = $this->createTestInvoice(true); // 3.32 USD * 900 = 2988.00 Bs
		// Paid in VEF cash (c_paiement id=106 LIQBS, bank account 2 CAJAVEF)
		$this->addInvoicePayment($fac, 3.32, 106, 2);

		// Force 0.01 Bs difference in Mock S2 to test S2 reconciliation
		$mock = new MockTransport(array(
			'machine_serial' => 'Z7C5550001',
			'flag50_igtf' => true,
			'forced_s2_delta' => 0.01,
		));
		$service = new FiscalPrintService($this->db, $mock);

		$result = $service->printInvoice($fac, $this->terminal, $this->user);
		$this->assertTrue($result['ok'], 'printInvoice failed: '.($result['error'] ?? ''));
		$this->assertSame('00000001', $result['fiscal_number']);
		$this->assertEqualsWithDelta(2988.01, $result['total_paid_ves'], 0.001);

		$fac->fetch($fac->id);
		$this->assertSame('00000001', $fac->array_options['options_fiscalprn_num']);
		$this->assertSame('Z7C5550001', $fac->array_options['options_fiscalprn_serial']);
	}

	public function testPrintInvoiceRejectsAlreadyPrintedDocument(): void
	{
		$fac = $this->createTestInvoice(true);
		$this->addInvoicePayment($fac, 3.32, 106, 2);

		$mock = new MockTransport(array('machine_serial' => 'Z7C5550001', 'flag50_igtf' => true));
		$service = new FiscalPrintService($this->db, $mock);

		$first = $service->printInvoice($fac, $this->terminal, $this->user);
		$this->assertTrue($first['ok']);

		$second = $service->printInvoice($fac, $this->terminal, $this->user);
		$this->assertFalse($second['ok']);
		$this->assertSame('ERR_ALREADY_PRINTED', $second['error_code']);
	}

	public function testMixedBolivarAndUsdPaymentsWithIgtfClose199(): void
	{
		$fac = $this->createTestInvoice(true); // 3.32 USD = 2988.00 Bs (rate 900)
		// Half in VEF (1.66 USD -> slot 01), half in USD (1.66 USD -> slot 20)
		$this->addInvoicePayment($fac, 1.66, 106, 2);
		$this->addInvoicePayment($fac, 1.66, 4, 1);

		$mock = new MockTransport(array('machine_serial' => 'Z7C5550001', 'flag50_igtf' => true));
		$service = new FiscalPrintService($this->db, $mock);

		$result = $service->printInvoice($fac, $this->terminal, $this->user);
		$this->assertTrue($result['ok'], 'Mixed IGTF print failed: '.($result['error'] ?? ''));

		// Verify 201..., 220..., and 199 were sent and IGTF 3% on USD portion (1494.00 * 3% = 44.82 Bs) was recorded
		$sentJoined = implode("\n", $mock->sentCommands);
		$this->assertStringContainsString("\n201", "\n".$sentJoined);
		$this->assertStringContainsString("\n220", "\n".$sentJoined);
		$this->assertStringContainsString("\n199", "\n".$sentJoined);
		$this->assertEqualsWithDelta(44.82, $result['total_igtf_ves'], 0.05);
	}

	public function testCreditNoteLoadsAffectedFiscalMetadataFromSourceInvoice(): void
	{
		$fac = $this->createTestInvoice(true);
		$this->addInvoicePayment($fac, 3.32, 106, 2);

		$mock = new MockTransport(array('machine_serial' => 'Z7C5550001', 'flag50_igtf' => true));
		$service = new FiscalPrintService($this->db, $mock);
		$invRes = $service->printInvoice($fac, $this->terminal, $this->user);
		$this->assertTrue($invRes['ok']);

		// Create Credit Note linked to $fac
		$nc = new Facture($this->db);
		$nc->socid = 1;
		$nc->date = dol_now();
		$nc->type = Facture::TYPE_CREDIT_NOTE;
		$nc->fk_facture_source = $fac->id;
		$nc->multicurrency_code = 'VEF';
		$nc->multicurrency_tx = 900.00;
		$ncId = $nc->create($this->user);
		$this->assertGreaterThan(0, $ncId, 'NC create failed: '.$nc->error);
		$nc->addline('Devolucion Harina PAN', 1.00, 1, 0.0, 0, 0, 0, 0, '', '', 0, 0, '', 'HT', 0, Product::TYPE_PRODUCT);
		$nc->validate($this->user);
		$nc->fetch($ncId);

		$mock->sentCommands = array();
		$ncRes = $service->printInvoice($nc, $this->terminal, $this->user);
		$this->assertTrue($ncRes['ok'], 'NC fiscal print failed: '.($ncRes['error'] ?? ''));

		$this->assertSame('00000001', $ncRes['fiscal_number']);
		$this->assertTrue(in_array('iF*00000001', $mock->sentCommands, true));
		$this->assertTrue(in_array('iI*Z7C5550001', $mock->sentCommands, true));

		// Also verify Report Z persistence
		$zRes = $service->printReportZ($this->terminal, $this->user);
		$this->assertTrue($zRes['ok'], 'printReportZ failed: '.($zRes['error'] ?? ''));
		$this->assertSame(1, $zRes['z_number']);
	}
}

if ($__entryScript === __FILE__) {
	exit(TestCase::runStandalone(FiscalPrintServiceTest::class));
}
