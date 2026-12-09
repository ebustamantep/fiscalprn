<?php
/**
 * Integration test for modFiscalPrn activation, SQL schema, facture extrafields, and FiscalTerminal CRUD.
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
require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
require_once DOL_DOCUMENT_ROOT.'/custom/fiscalprn/core/modules/modFiscalPrn.class.php';

$terminalClass = DOL_DOCUMENT_ROOT.'/custom/fiscalprn/class/fiscalterminal.class.php';
if (file_exists($terminalClass)) {
	require_once $terminalClass;
}

use PHPUnit\Framework\TestCase;

class FiscalTerminalTest extends TestCase
{
	/** @var DoliDB */
	private $db;

	/** @var User */
	private $user;

	protected function setUp(): void
	{
		global $db, $user, $conf, $langs;
		$this->db = $db;
		$user = new User($this->db);
		$user->fetch(1);
		$user->loadRights();
		$this->user = $user;
		if (!is_object($langs)) {
			$langs = new Translate('', $conf);
		}
		$langs->setDefaultLang('es_ES');
	}

	public function testModuleActivationCreatesTablesAndExtrafields(): void
	{
		$mod = new modFiscalPrn($this->db);
		$res = $mod->init();
		$this->assertGreaterThan(0, $res, 'modFiscalPrn::init() failed: '.$mod->error);

		foreach (array('fiscalprn_terminal', 'fiscalprn_document', 'fiscalprn_zreport') as $table) {
			$resTbl = $this->db->query("SHOW TABLES LIKE '".$this->db->escape($this->db->prefix().$table)."'");
			$this->assertTrue($resTbl && $this->db->num_rows($resTbl) === 1, 'Missing table '.$table);
		}

		$extra = new ExtraFields($this->db);
		$extra->fetch_name_optionals_label('facture');
		$this->assertTrue(isset($extra->attributes['facture']['label']['fiscalprn_num']), 'Missing extrafield fiscalprn_num');
		$this->assertTrue(isset($extra->attributes['facture']['label']['fiscalprn_serial']), 'Missing extrafield fiscalprn_serial');
		$this->assertTrue(isset($extra->attributes['facture']['label']['fiscalprn_z']), 'Missing extrafield fiscalprn_z');
		$this->assertTrue(isset($extra->attributes['facture']['label']['fiscalprn_status']), 'Missing extrafield fiscalprn_status');
	}

	public function testTerminalCrudAndPaymentSlotResolution(): void
	{
		$term = new FiscalTerminal($this->db);
		$term->code = 'TEST-TERM-'.uniqid();
		$term->label = 'Caja Test Pos 9';
		$term->pos_terminal = '9';
		$term->transport_type = FiscalTerminal::TRANSPORT_MOCK;
		$term->serial_port = 'COM99';
		$term->tcp_host = '127.0.0.1';
		$term->tcp_port = 8090;
		$term->printer_model = 'HKA80';
		$term->flag21 = '00';
		$term->flag50_igtf = 1;
		$term->status = 1;

		$id = $term->create($this->user);
		$this->assertGreaterThan(0, $id, 'FiscalTerminal::create failed: '.$term->error);

		$loaded = new FiscalTerminal($this->db);
		$this->assertGreaterThan(0, $loaded->fetchForPosTerminal('9'));
		$this->assertSame($term->code, $loaded->code);
		$this->assertSame(1, $loaded->resolvePaymentSlot('LIQBS', false));
		$this->assertSame(13, $loaded->resolvePaymentSlot('CB', false));
		$this->assertSame(14, $loaded->resolvePaymentSlot('VIR', false));
		$this->assertSame(20, $loaded->resolvePaymentSlot('LIQ', true));

		$transport = $loaded->buildTransport();
		$this->assertTrue($transport instanceof MockTransport);

		$delRes = $loaded->delete($this->user);
		$this->assertGreaterThan(0, $delRes);
	}
}

if ($__entryScript === __FILE__) {
	exit(TestCase::runStandalone(FiscalTerminalTest::class));
}
