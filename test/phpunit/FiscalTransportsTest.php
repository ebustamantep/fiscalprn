<?php
/**
 * Unit tests for FiscalTransportInterface implementations (MockTransport, TcpSocketTransport, LocalCliTransport).
 */

require_once __DIR__.'/bootstrap_standalone.php';
require_once dirname(__DIR__, 2).'/class/protocol/tfhkastatusparser.class.php';

$base = dirname(__DIR__, 2).'/class/transport';
foreach (array('fiscaltransport.interface.php', 'mocktransport.class.php', 'tcpsockettransport.class.php', 'localclitransport.class.php') as $f) {
	if (file_exists($base.'/'.$f)) {
		require_once $base.'/'.$f;
	}
}

use PHPUnit\Framework\TestCase;

class FiscalTransportsTest extends TestCase
{
	/** @var string[] */
	private $tempDirs = array();

	protected function tearDown(): void
	{
		foreach ($this->tempDirs as $dir) {
			if (is_dir($dir)) {
				$files = glob($dir.'/*');
				if (is_array($files)) {
					foreach ($files as $f) {
						@unlink($f);
					}
				}
				@rmdir($dir);
			}
		}
		$this->tempDirs = array();
	}

	public function testMockTransportSimulatesInvoiceS2IgtfAndIncrementsS1(): void
	{
		$mock = new MockTransport(array(
			'machine_serial' => 'Z7C9999988',
			'rif' => 'J312171197',
			'flag50_igtf' => true,
		));

		$this->assertTrue($mock->checkPrinter());
		$fpStatus = $mock->readFpStatus();
		$this->assertTrue($fpStatus['is_ready']);

		// Send exempt Bs. 1000.00 x 1 + General 16% Bs. 2000.00 x 1 (IVA 320.00)
		$batch = $mock->sendBatch(array(
			'iR*J-12345678-9',
			'iS*Cliente Minimarket',
			' 000010000000001000Harina PAN',
			'!000020000000001000Mayonesa',
		));
		$this->assertTrue($batch['ok']);
		$this->assertSame(4, $batch['processed']);

		$s2 = $mock->uploadStatus('S2');
		$this->assertEqualsWithDelta(3000.00, $s2['subtotal_bases_ves'], 0.001);
		$this->assertEqualsWithDelta(320.00, $s2['subtotal_tax_ves'], 0.001);
		$this->assertEqualsWithDelta(3320.00, $s2['amount_payable_ves'], 0.001);

		// Pay Bs. 1000.00 in VEF + Bs. 2320.00 in USD (triggers IGTF 3% = 69.60) + close 199
		$payBatch = $mock->sendBatch(array(
			'201000000100000',
			'220000000232000',
			'199',
		));
		$this->assertTrue($payBatch['ok']);

		$s1 = $mock->uploadStatus('S1');
		$this->assertSame('00000001', $s1['last_invoice']);
		$this->assertSame('Z7C9999988', $s1['machine_serial']);
		$this->assertEqualsWithDelta(3389.60, $s1['total_daily_sales'], 0.01);
	}

	public function testTcpSocketTransportFramingAndAbortOnNak(): void
	{
		// Create connected Unix/TCP socket pair via stream_socket_pair (or fallback TCP server)
		$pair = @stream_socket_pair(STREAM_PF_INET, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
		if ($pair === false) {
			$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
			$this->assertTrue($server !== false, 'Could not bind ephemeral TCP server: '.$errstr);
			$addr = stream_socket_get_name($server, false);
			$parts = explode(':', (string) $addr);
			$port = (int) end($parts);
			$client = stream_socket_client('tcp://127.0.0.1:'.$port, $errno, $errstr, 2);
			$accepted = stream_socket_accept($server, 2);
			fclose($server);
			$pair = array($client, $accepted);
		}

		// Pre-populate server side responses for 2 SendCmd calls: True then False
		fwrite($pair[1], "Resultado:True\0Resultado:False\0");
		fflush($pair[1]);

		$transport = TcpSocketTransport::fromExistingStream($pair[0], 2, 5);
		$res = $transport->sendBatch(array(
			'iR*J-12345678-9',
			'!INVALID_LINE',
			'101',
		));

		$this->assertFalse($res['ok']);
		$this->assertSame(1, $res['processed']);
		$this->assertSame(1, $res['failed_index']);

		// Read what client actually sent to server socket
		stream_set_blocking($pair[1], false);
		$received = stream_get_contents($pair[1]);
		$this->assertSame("SendCmd():iR*J-12345678-9\0SendCmd():!INVALID_LINE\0", $received);

		@fclose($pair[0]);
		@fclose($pair[1]);
	}

	public function testLocalCliTransportWritesIsolatedPortFileAndBatchFile(): void
	{
		$dir = sys_get_temp_dir().'/fiscalprn_cli_test_'.uniqid();
		mkdir($dir, 0777, true);
		$this->tempDirs[] = $dir;

		// Dummy Windows .cmd executable that simulates IntTFHKA.exe behavior
		$dummyExe = $dir.'/dummy_inttfhka.cmd';
		$cmdBody = "@echo off\r\n"
			."set ARG=%*\r\n"
			."echo %ARG% | findstr /C:\"CheckFprinter\" >nul && (echo TRUE > Retorno.txt & exit /b 0)\r\n"
			."echo %ARG% | findstr /C:\"ReadFpStatus\" >nul && (echo TRUE 4 0 > status_error.txt & exit /b 0)\r\n"
			."echo %ARG% | findstr /C:\"SendFileCmd\" >nul && (echo 2 > Retorno.txt & exit /b 0)\r\n"
			."echo TRUE > Retorno.txt\r\n";
		file_put_contents($dummyExe, $cmdBody);

		$cli = new LocalCliTransport('COM99', $dir, $dummyExe);
		$this->assertTrue($cli->checkPrinter());
		$this->assertSame('COM99', trim((string) file_get_contents($dir.'/Puerto.dat')));

		$status = $cli->readFpStatus();
		$this->assertSame(4, $status['status_code']);
		$this->assertTrue($status['is_ready']);

		$batch = $cli->sendBatch(array('!000000100000001000Harina', '101'));
		$this->assertTrue($batch['ok']);
		$this->assertSame(2, $batch['processed']);
		$batchContents = (string) file_get_contents($dir.'/batch_cmd.txt');
		$this->assertSame("!000000100000001000Harina\n101", $batchContents);
	}
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
	exit(TestCase::runStandalone(FiscalTransportsTest::class));
}
