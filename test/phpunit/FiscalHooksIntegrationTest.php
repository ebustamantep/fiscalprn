<?php
$__entryScript = isset($_SERVER['SCRIPT_FILENAME']) ? realpath($_SERVER['SCRIPT_FILENAME']) : '';

$_SERVER['SCRIPT_FILENAME'] = __FILE__;
$_SERVER['PHP_SELF'] = '/custom/fiscalprn/test/phpunit/FiscalHooksIntegrationTest.php';

if (!defined('NOLOGIN')) {
	define('NOLOGIN', 1);
}
if (!defined('NOCSRFCHECK')) {
	define('NOCSRFCHECK', 1);
}
if (!defined('NOTOKENRENEWAL')) {
	define('NOTOKENRENEWAL', 1);
}

require_once __DIR__.'/bootstrap_standalone.php';
require_once __DIR__.'/../../../../master.inc.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/hookmanager.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
require_once __DIR__.'/../../class/fiscalterminal.class.php';
require_once __DIR__.'/../../class/fiscaldocument.class.php';
require_once __DIR__.'/../../class/fiscalprintservice.class.php';
require_once __DIR__.'/../../class/transport/mocktransport.class.php';

use PHPUnit\Framework\TestCase;

class FiscalHooksIntegrationTest extends TestCase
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
		$langs->load('fiscalprn@fiscalprn');

		$this->terminal = new FiscalTerminal($this->db);
		$this->terminal->code = 'MOCK-HK-'.uniqid();
		$this->terminal->label = 'Terminal Mock Hooks';
		$this->terminal->pos_terminal = '1';
		$this->terminal->transport_type = FiscalTerminal::TRANSPORT_MOCK;
		$this->terminal->printer_model = 'HKA80';
		$this->terminal->flag21 = '00';
		$this->terminal->flag50_igtf = 1;
		$this->terminal->expected_serial = 'Z7C5550099';
		$this->terminal->status = 1;
		$this->terminal->create($this->user);
	}

	protected function tearDown(): void
	{
		$this->db->rollback();
	}

	private function createPaidInvoice(): Facture
	{
		$fac = new Facture($this->db);
		$fac->socid = 1;
		$fac->date = dol_now();
		$fac->type = Facture::TYPE_STANDARD;
		$fac->module_source = 'takepos';
		$fac->pos_source = '1';
		$fac->multicurrency_code = 'VEF';
		$fac->multicurrency_tx = 900.00;
		$facId = $fac->create($this->user);
		$this->assertGreaterThan(0, $facId);
		$fac->addline('Harina PAN 1 kg', 1.00, 1, 0.0, 0, 0, 0, 0, '', '', 0, 0, '', 'HT', 0, Product::TYPE_PRODUCT);
		$fac->validate($this->user);

		$pay = new Paiement($this->db);
		$pay->datepaye = dol_now();
		$pay->fk_account = 2;
		$pay->paiementid = 106;
		$pay->paiementcode = 'LIQ';
		$pay->multicurrency_amounts = array($fac->id => 900.00);
		$pay->multicurrency_code = array($fac->id => 'VEF');
		$pay->multicurrency_tx = array($fac->id => 900.00);
		$pay->create($this->user, 1);
		$pay->addPaymentToBank($this->user, 'payment', '(CustomerInvoicePayment)', 2, '', '');
		$fac->setPaid($this->user);
		$fac->fetch($facId);

		return $fac;
	}

	public function testActionButtonsCoexistsWithPosplusReplaceHook(): void
	{
		global $conf;

		$actionsFile = __DIR__.'/../../class/actions_fiscalprn.class.php';
		$this->assertFileExists($actionsFile, 'ActionsFiscalprn file must exist');

		$prevCashCount = isset($conf->global->POSPLUS_CASHCOUNT) ? $conf->global->POSPLUS_CASHCOUNT : null;
		$conf->global->POSPLUS_CASHCOUNT = '1';

		$hm = new HookManager($this->db);
		$hm->initHooks(array('takeposfrontend'));

		$baseMenus = array(
			array('title' => 'CloseCashFence', 'action' => 'CloseCashFence();'),
			array('title' => 'BaseButton', 'action' => 'BaseAction();'),
		);
		$parameters = array('menus' => $baseMenus);
		$obj = new stdClass();
		$act = '';
		$res = $hm->executeHooks('ActionButtons', $parameters, $obj, $act);

		if ($prevCashCount === null) {
			unset($conf->global->POSPLUS_CASHCOUNT);
		} else {
			$conf->global->POSPLUS_CASHCOUNT = $prevCashCount;
		}

		$this->assertGreaterThanOrEqual(0, $res);

		$actions = array();
		foreach ($hm->resArray as $resGroup) {
			if (is_array($resGroup)) {
				foreach ($resGroup as $menu) {
					if (isset($menu['action'])) {
						$actions[] = $menu['action'];
					}
				}
			}
		}

		$this->assertTrue(in_array('BaseAction();', $actions, true), 'Base button must survive POSPlus replace');
		$this->assertTrue(in_array("PosplusCashSession('');", $actions, true), 'POSPlus cash session button must survive');
		$this->assertTrue(in_array('FiscalPrnPrintCurrent();', $actions, true), 'FiscalPrnPrintCurrent must coexist after POSPlus');
		$this->assertTrue(in_array('FiscalPrnOpenConsole();', $actions, true), 'FiscalPrnOpenConsole must coexist after POSPlus');
	}

	public function testTakePosInvoiceHeaderShowsExplicitPrintButtonThenReprintBadge(): void
	{
		$actionsFile = __DIR__.'/../../class/actions_fiscalprn.class.php';
		$this->assertFileExists($actionsFile, 'ActionsFiscalprn file must exist');

		$fac = $this->createPaidInvoice();

		$hm = new HookManager($this->db);
		$hm->initHooks(array('takeposinvoice'));

		$parameters = array();
		$act = '';
		$res = $hm->executeHooks('completeTakePosInvoiceHeader', $parameters, $fac, $act);
		$this->assertGreaterThanOrEqual(0, $res);
		$this->assertStringContainsString('FiscalPrnPrintInvoice('.$fac->id.')', $hm->resPrint);
		$this->assertStringContainsString('Imprimir Fiscal', $hm->resPrint);

		// Now print fiscal document via FiscalPrintService and check header switches to Copia Fiscal
		$mock = new MockTransport(array('machine_serial' => 'Z7C5550099', 'flag50_igtf' => true));
		$service = new FiscalPrintService($this->db, $mock);
		$printRes = $service->printInvoice($fac, $this->terminal, $this->user);
		$this->assertTrue($printRes['ok']);

		$hm2 = new HookManager($this->db);
		$hm2->initHooks(array('takeposinvoice'));
		$hm2->executeHooks('completeTakePosInvoiceHeader', $parameters, $fac, $act);
		$this->assertStringContainsString('FiscalPrnReprintInvoice('.$fac->id.')', $hm2->resPrint);
		$this->assertStringContainsString('#00000001', $hm2->resPrint);
	}

	public function testInvoiceCardHookRendersExplicitFiscalButtonOnValidatedInvoice(): void
	{
		$actionsFile = __DIR__.'/../../class/actions_fiscalprn.class.php';
		$this->assertFileExists($actionsFile, 'ActionsFiscalprn file must exist');

		$fac = $this->createPaidInvoice();

		$hm = new HookManager($this->db);
		$hm->initHooks(array('invoicecard'));

		$parameters = array();
		$act = '';
		$res = $hm->executeHooks('addMoreActionsButtons', $parameters, $fac, $act);
		$this->assertGreaterThanOrEqual(0, $res);
		$this->assertStringContainsString('Imprimir Fiscal', $hm->resPrint);
		$this->assertStringContainsString('fiscalprn_print', $hm->resPrint);
	}
}

if ($__entryScript === __FILE__) {
	exit(TestCase::runStandalone(FiscalHooksIntegrationTest::class));
}
