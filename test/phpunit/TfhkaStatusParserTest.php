<?php
/**
 * Unit tests for TfhkaStatusParser (TFHKA Protocol V8.5.0 Venezuela: TCP pipe & CLI fixed-width).
 */

require_once __DIR__.'/bootstrap_standalone.php';

$parserFile = dirname(__DIR__, 2).'/class/protocol/tfhkastatusparser.class.php';
if (file_exists($parserFile)) {
	require_once $parserFile;
}

use PHPUnit\Framework\TestCase;

class TfhkaStatusParserTest extends TestCase
{
	public function testParseFpStatusFormats(): void
	{
		$tcpOk = TfhkaStatusParser::parseFpStatus('4 0');
		$this->assertSame(4, $tcpOk['status_code']);
		$this->assertSame(0, $tcpOk['error_code']);
		$this->assertTrue($tcpOk['is_ready']);
		$this->assertFalse($tcpOk['in_fiscal_tx']);
		$this->assertFalse($tcpOk['has_error']);

		$cliOk = TfhkaStatusParser::parseFpStatus("TRUE   1   0\r\n");
		$this->assertSame(1, $cliOk['status_code']);
		$this->assertSame(0, $cliOk['error_code']);
		$this->assertTrue($cliOk['is_ready']);
		$this->assertTrue($cliOk['is_training_mode']);

		$paperOut = TfhkaStatusParser::parseFpStatus('5 1');
		$this->assertSame(5, $paperOut['status_code']);
		$this->assertSame(1, $paperOut['error_code']);
		$this->assertFalse($paperOut['is_ready']);
		$this->assertTrue($paperOut['in_fiscal_tx']);
		$this->assertTrue($paperOut['has_error']);
		$this->assertStringContainsString('papel', strtolower($paperOut['error_label']));
	}

	public function testParseS1FromTcpPipeAndCliFixedWidth(): void
	{
		// TCP Form1.cs:221-225 format (16 pipe-separated fields)
		$tcpFields = array(
			'1',           // 0 CashierNumber
			'12500.50',    // 1 TotalDailySales
			'00000015',    // 2 LastInvoiceNumber
			'15',          // 3 QuantityOfInvoicesToday
			'00000000',    // 4 LastDebitNoteNumber
			'0',           // 5 QuantityOfDebitNotesToday
			'00000002',    // 6 LastCreditNoteNumber
			'2',           // 7 QuantityOfCreditNotesToday
			'00000004',    // 8 LastNonFiscalDocNumber
			'4',           // 9 QuantityNonFiscalDocuments
			'10',          // 10 AuditReportsCounter
			'12',          // 11 DailyClosureCounter
			'J312171197 ', // 12 RIF
			'Z7C1234567',  // 13 RegisteredMachineNumber
			'14:30:05',    // 14 Time
			'08-12-26',    // 15 Date
		);
		$parsedTcp = TfhkaStatusParser::parseS1($tcpFields);
		$this->assertSame('00000015', $parsedTcp['last_invoice']);
		$this->assertSame('00000002', $parsedTcp['last_credit_note']);
		$this->assertSame('Z7C1234567', $parsedTcp['machine_serial']);
		$this->assertSame('J312171197', $parsedTcp['rif']);
		$this->assertSame(12, $parsedTcp['z_counter']);
		$this->assertEqualsWithDelta(12500.50, $parsedTcp['total_daily_sales'], 0.001);

		// CLI fixed-width Family B (114 chars, Manual V8.5.0 Table 45 pp.54-55)
		$cliB = 'S101'
			.' '
			.'00000000001250050' // 5..21 (17)
			.' '
			.'00000015'          // 23..30 (8)
			.' '
			.'00015'             // 32..36 (5)
			.' '
			.'00000004'          // 38..45 (8)
			.' '
			.'00004'             // 47..51 (5)
			.' '
			.'0012'              // 53..56 (4) Z counter
			.' '
			.'0010'              // 58..61 (4) Audit counter
			.' '
			.'J312171197 '       // 63..73 (11) RIF
			.' '
			.'Z1B1234567'        // 75..84 (10) Serial
			.' '
			.'143005'            // 86..91 (6) HHMMSS
			.' '
			.'081226'            // 93..98 (6) DDMMYY
			.' '
			.'00000002'          // 100..107 (8) Last NC
			.' '
			.'00002';            // 109..113 (5) Qty NC
		$parsedCliB = TfhkaStatusParser::parseS1($cliB);
		$this->assertSame('00000015', $parsedCliB['last_invoice']);
		$this->assertSame('00000002', $parsedCliB['last_credit_note']);
		$this->assertSame('Z1B1234567', $parsedCliB['machine_serial']);
		$this->assertSame('J312171197', $parsedCliB['rif']);
		$this->assertSame(12, $parsedCliB['z_counter']);
		$this->assertEqualsWithDelta(12500.50, $parsedCliB['total_daily_sales'], 0.001);

		// CLI fixed-width Family A (129 chars, Manual V8.5.0 Table 45 pp.55-56)
		$cliA = 'S101'
			.' '
			.'00000000001250050' // 5..21 (17)
			.' '
			.'00000015'          // 23..30 (8)
			.' '
			.'00015'             // 32..36 (5)
			.' '
			.'00000001'          // 38..45 (8) Last ND
			.' '
			.'00001'             // 47..51 (5) Qty ND
			.' '
			.'00000002'          // 53..60 (8) Last NC
			.' '
			.'00002'             // 62..66 (5) Qty NC
			.' '
			.'00000004'          // 68..75 (8) Last DNF
			.' '
			.'00004'             // 77..81 (5) Qty DNF
			.' '
			.'0012'              // 83..86 (4) Z counter
			.' '
			.'0010'              // 88..91 (4) Audit counter
			.' '
			.'J312171197 '       // 93..103 (11) RIF
			.' '
			.'Z7C1234567'        // 105..114 (10) Serial
			.' '
			.'143005'            // 116..121 (6) HHMMSS
			.' '
			.'081226';           // 123..128 (6) DDMMYY
		$parsedCliA = TfhkaStatusParser::parseS1($cliA);
		$this->assertSame('00000015', $parsedCliA['last_invoice']);
		$this->assertSame('00000002', $parsedCliA['last_credit_note']);
		$this->assertSame('Z7C1234567', $parsedCliA['machine_serial']);
		$this->assertSame(12, $parsedCliA['z_counter']);
	}

	public function testParseS2ExtractsAmountPayableInBolivares(): void
	{
		// TCP Form1.cs:230-231 format
		$s2Tcp = TfhkaStatusParser::parseS2(array('2862.07', '457.93', '3', '3320.00', '0', '1'));
		$this->assertEqualsWithDelta(2862.07, $s2Tcp['subtotal_bases_ves'], 0.001);
		$this->assertEqualsWithDelta(457.93, $s2Tcp['subtotal_tax_ves'], 0.001);
		$this->assertEqualsWithDelta(3320.00, $s2Tcp['amount_payable_ves'], 0.001);
		$this->assertSame(1, $s2Tcp['doc_type']);

		// CLI fixed-width 82 chars (Table 46 p.57)
		$s2Cli = 'S2'
			.' '
			.'0000000286207' // 3..15 (13)
			.'  '
			.'0000000045793' // 18..30 (13)
			.'  '
			.'0000000000000' // 33..45 (13)
			.' '
			.'0000000003000' // 47..59 (13)
			.'  '
			.'0000000332000' // 62..74 (13)
			.' '
			.'0000'          // 76..79 (4)
			.' '
			.'1';            // 81 (1)
		$parsedCli = TfhkaStatusParser::parseS2($s2Cli);
		$this->assertEqualsWithDelta(2862.07, $parsedCli['subtotal_bases_ves'], 0.001);
		$this->assertEqualsWithDelta(457.93, $parsedCli['subtotal_tax_ves'], 0.001);
		$this->assertEqualsWithDelta(3320.00, $parsedCli['amount_payable_ves'], 0.001);
		$this->assertSame(1, $parsedCli['doc_type']);
	}

	public function testParseS3AndS5AndReportXZ(): void
	{
		$s3Tcp = TfhkaStatusParser::parseS3(array('2', '16.00', '2', '8.00', '2', '31.00', '000100'));
		$this->assertEqualsWithDelta(16.00, $s3Tcp['rate1'], 0.001);
		$this->assertSame(2, $s3Tcp['rate1_mode']); // 2 = Excluded

		$s5Tcp = TfhkaStatusParser::parseS5(array('J312171197', 'Z7C1234567', '0001', '2048', '2040', '125'));
		$this->assertSame('Z7C1234567', $s5Tcp['machine_serial']);
		$this->assertSame(125, $s5Tcp['registered_documents']);

		$repTcp = TfhkaStatusParser::parseReportXZ(array(
			'0013', '08-12-2026', '18:00:00', '00000015', '08-12-2026', '17:55:00',
			'00000002', '00000000', '00000004',
			'5000.00', '10000.00', '1600.00', '0.00', '0.00', '0.00', '0.00',
			'0.00', '0.00', '0.00', '0.00', '0.00', '0.00', '0.00', '200.00',
			'32.00', '0.00', '0.00', '0.00', '0.00', '0.00',
		));
		$this->assertSame(13, $repTcp['z_number']);
		$this->assertSame('00000015', $repTcp['last_invoice']);
		$this->assertEqualsWithDelta(5000.00, $repTcp['exempt_sales_ves'], 0.001);
		$this->assertEqualsWithDelta(10000.00, $repTcp['general_base_ves'], 0.001);
		$this->assertEqualsWithDelta(1600.00, $repTcp['general_tax_ves'], 0.001);
	}
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
	exit(TestCase::runStandalone(TfhkaStatusParserTest::class));
}
