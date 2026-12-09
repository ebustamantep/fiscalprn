<?php
$__entryScript = isset($_SERVER['SCRIPT_FILENAME']) ? realpath($_SERVER['SCRIPT_FILENAME']) : '';

require_once __DIR__.'/bootstrap_standalone.php';
require_once __DIR__.'/../../class/transport/tcpsockettransport.class.php';

if (!function_exists('dol_include_once')) {
	// Load lib/fiscalprn.lib.php standalone without booting full Dolibarr UI
	require_once __DIR__.'/../../lib/fiscalprn.lib.php';
}

use PHPUnit\Framework\TestCase;

class ClientAgentPackageTest extends TestCase
{
	public function testCompiledAgentArtifactsAndConfigExist(): void
	{
		$base = dirname(__DIR__, 2).'/client-agent';
		$exe = $base.'/dist/AgenteFiscalHKA.exe';
		$dll = $base.'/dist/TfhkaNet.dll';
		$cfg = $base.'/dist/AgenteFiscalHKA.exe.config';
		$manifest = $base.'/src/app.manifest';
		$ini = $base.'/dist/settings.ini';
		$readme = $base.'/dist/README-CAJA.txt';

		$this->assertFileExists($exe, 'Compiled AgenteFiscalHKA.exe must exist');
		$this->assertFileExists($dll, 'Bundled TfhkaNet.dll must exist');
		$this->assertFileExists($cfg, 'AgenteFiscalHKA.exe.config must exist');
		$this->assertFileExists($manifest, 'app.manifest must exist');
		$this->assertFileExists($ini, 'Default settings.ini must exist');
		$this->assertFileExists($readme, 'README-CAJA.txt must exist');

		$cfgXml = file_get_contents($cfg);
		$this->assertStringContainsString('useLegacyV2RuntimeActivationPolicy="true"', $cfgXml);
		$this->assertStringContainsString('version="v4.0"', $cfgXml);

		$manifestXml = file_get_contents($manifest);
		$this->assertStringContainsString('level="asInvoker"', $manifestXml);
		$this->assertStringNotContainsString('requireAdministrator', $manifestXml);

		$this->assertTrue(function_exists('fiscalprnBuildAgentZip'), 'fiscalprnBuildAgentZip helper must exist');

		$dummyTerm = new stdClass();
		$dummyTerm->code = 'CAJA-TEST';
		$dummyTerm->label = 'Caja Test';
		$dummyTerm->serial_port = 'COM7';
		$dummyTerm->tcp_host = '0.0.0.0';
		$dummyTerm->tcp_port = 8199;
		$dummyTerm->printer_model = 'HKA80';

		$tmpZip = sys_get_temp_dir().'/fiscalprn_agent_test_'.uniqid().'.zip';
		$resZip = fiscalprnBuildAgentZip($dummyTerm, $base.'/dist', $tmpZip);
		$this->assertTrue($resZip['ok'], 'Zip builder failed: '.($resZip['error'] ?? ''));
		$this->assertFileExists($tmpZip);

		$zip = new ZipArchive();
		$this->assertSame(true, $zip->open($tmpZip));
		$this->assertNotEmpty($zip->getFromName('AgenteFiscalHKA.exe'));
		$this->assertNotEmpty($zip->getFromName('TfhkaNet.dll'));
		$this->assertNotEmpty($zip->getFromName('AgenteFiscalHKA.exe.config'));
		$this->assertNotEmpty($zip->getFromName('README-CAJA.txt'));
		$packagedIni = (string) $zip->getFromName('settings.ini');
		$this->assertStringContainsString('ComPort=COM7', $packagedIni);
		$this->assertStringContainsString('TcpPort=8199', $packagedIni);
		$zip->close();
		@unlink($tmpZip);
	}

	public function testAgentTcpServerMockModeRespondsToTcpSocketTransport(): void
	{
		$exe = dirname(__DIR__, 2).'/client-agent/dist/AgenteFiscalHKA.exe';
		$this->assertFileExists($exe, 'AgenteFiscalHKA.exe must exist before launching dry-run test');

		// Reserve ephemeral free port cleanly
		$probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
		$this->assertTrue($probe !== false, 'Failed to allocate ephemeral port: '.$errstr);
		$sockName = stream_socket_get_name($probe, false);
		fclose($probe);
		$parts = explode(':', $sockName);
		$port = (int) end($parts);
		$this->assertGreaterThan(1024, $port);

		$cmd = array(
			$exe,
			'--headless',
			'--dry-run',
			'--host=127.0.0.1',
			'--port='.(string) $port,
		);
		$spec = array(
			0 => array('file', 'NUL', 'r'),
			1 => array('file', 'NUL', 'w'),
			2 => array('file', 'NUL', 'w'),
		);
		$proc = proc_open($cmd, $spec, $pipes, dirname($exe), null, array('bypass_shell' => true));
		$this->assertTrue(is_resource($proc), 'Failed to start AgenteFiscalHKA.exe process');

		$transport = null;
		try {
			$connected = false;
			$deadline = microtime(true) + 6.0;
			while (microtime(true) < $deadline) {
				$t = new TcpSocketTransport('127.0.0.1', $port, 1, 5);
				if ($t->checkPrinter()) {
					$transport = $t;
					$connected = true;
					break;
				}
				usleep(120000);
			}

			$this->assertTrue($connected, 'Failed to connect to headless agent on port '.$port);

			$fp = $transport->readFpStatus();
			$this->assertSame(4, $fp['status_code']);
			$this->assertSame(0, $fp['error_code']);

			$this->assertTrue($transport->sendCmd('I0X'));

			$s1 = $transport->uploadStatus('S1');
			$this->assertNotEmpty($s1['machine_serial'] ?? '');
		} finally {
			$transport = null;
			@proc_terminate($proc);
			@proc_close($proc);
		}
	}
}

if ($__entryScript === __FILE__) {
	exit(TestCase::runStandalone(ClientAgentPackageTest::class));
}
