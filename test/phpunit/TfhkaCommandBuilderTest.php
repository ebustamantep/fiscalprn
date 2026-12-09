<?php
/**
 * Unit tests for TfhkaModelProfile and TfhkaCommandBuilder (TFHKA Protocol V8.5.0 Venezuela).
 */

require_once __DIR__.'/bootstrap_standalone.php';

$profileFile = dirname(__DIR__, 2).'/class/protocol/tfhkamodelprofile.class.php';
$builderFile = dirname(__DIR__, 2).'/class/protocol/tfhkacommandbuilder.class.php';
if (file_exists($profileFile)) {
	require_once $profileFile;
}
if (file_exists($builderFile)) {
	require_once $builderFile;
}

use PHPUnit\Framework\TestCase;

class TfhkaCommandBuilderTest extends TestCase
{
	public function testSanitizeAndTruncateForSrp350AndHka80(): void
	{
		$srpProfile = TfhkaModelProfile::fromModel('SRP350');
		$hkaProfile = TfhkaModelProfile::fromModel('HKA80');

		$this->assertSame(37, $srpProfile->maxItemDescLength);
		$this->assertSame(127, $hkaProfile->maxItemDescLength);
		$this->assertFalse($srpProfile->supportsDebitNote);
		$this->assertTrue($hkaProfile->supportsDebitNote);

		$srpBuilder = new TfhkaCommandBuilder($srpProfile, '00', false);
		$hkaBuilder = new TfhkaCommandBuilder($hkaProfile, '00', true);

		$rawLabel = "Champú \"Head & Shoulders\" Limpieza Renovadora 375 ml\r\nExtra";
		$cleanSrp = $srpBuilder->sanitizeText($rawLabel, $srpProfile->maxItemDescLength);
		$cleanHka = $hkaBuilder->sanitizeText($rawLabel, $hkaProfile->maxItemDescLength);

		$this->assertSame(37, strlen($cleanSrp));
		$this->assertStringNotContainsString("\n", $cleanSrp);
		$this->assertStringNotContainsString("\r", $cleanSrp);
		$this->assertStringContainsString('Champu', $cleanSrp);
		$this->assertTrue(strlen($cleanHka) <= 127 && strlen($cleanHka) > 37);
	}

	public function testSrp350RejectsExtendedFlag21Mode30(): void
	{
		$srpProfile = TfhkaModelProfile::fromModel('SRP350');
		$this->expectException(\InvalidArgumentException::class);
		new TfhkaCommandBuilder($srpProfile, '30', false);
	}

	public function testBuildInvoiceItemsExemptAndGeneralWithDiscount(): void
	{
		$profile = TfhkaModelProfile::fromModel('HKA80');
		$builder = new TfhkaCommandBuilder($profile, '00', false);

		// Exempt item (slot 0 -> leading space 0x20), Bs. 1077.50, qty 2.000
		$exemptLines = $builder->buildItemLines('INVOICE', 0, 1077.50, 2.0, 'Harina de Maíz P.A.N. 1 kg');
		$this->assertCount(1, $exemptLines);
		$this->assertSame(' 000010775000002000Harina de Maiz P.A.N. 1 kg', $exemptLines[0]);

		// General 16% item (slot 1 -> '!'), Bs. 2810.88, qty 1.500, 10% discount
		$taxedLines = $builder->buildItemLines('INVOICE', 1, 2810.88, 1.5, 'Mayonesa Mavesa 445 g', 10.0);
		$this->assertCount(2, $taxedLines);
		$this->assertSame('!000028108800001500Mayonesa Mavesa 445 g', $taxedLines[0]);
		$this->assertSame('p-1000', $taxedLines[1]);

		// Reduced 8% item (slot 2 -> '"')
		$reducedLines = $builder->buildItemLines('INVOICE', 2, 50.00, 1.0, 'Producto Reducido');
		$this->assertSame('"000000500000001000Producto Reducido', $reducedLines[0]);
	}

	public function testBuildCreditNoteRequiresFiveMandatoryHeadersAndPlacesCommentAfterItem(): void
	{
		$profile = TfhkaModelProfile::fromModel('PP9PLUS');
		$builder = new TfhkaCommandBuilder($profile, '00', true);

		$headers = $builder->buildCreditNoteHeader(
			'00000015',
			'08/12/2026',
			'Z7C1234567',
			'J-31217119-7',
			'Comercial Minimarket C.A.',
			array('Ref Dolibarr: TC1-2612-0001')
		);

		$this->assertSame('iF*00000015', $headers[0]);
		$this->assertSame('iD*08/12/2026', $headers[1]);
		$this->assertSame('iI*Z7C1234567', $headers[2]);
		$this->assertSame('iR*J-31217119-7', $headers[3]);
		$this->assertSame('iS*Comercial Minimarket C.A.', $headers[4]);
		$this->assertSame('i01Ref Dolibarr: TC1-2612-0001', $headers[5]);

		// Manual p.39: in Credit Notes, comments '@' must come AFTER a product item
		$ncItemLines = $builder->buildItemLines('CREDIT_NOTE', 1, 500.00, 1.0, 'Refresco Coca-Cola 2 L', 0.0, 'Devolucion envase');
		$this->assertCount(2, $ncItemLines);
		$this->assertSame('d1000005000000001000Refresco Coca-Cola 2 L', $ncItemLines[0]);
		$this->assertSame('@Devolucion envase', $ncItemLines[1]);
	}

	public function testBuildCreditNoteThrowsWhenSerialMissing(): void
	{
		$profile = TfhkaModelProfile::fromModel('HKA80');
		$builder = new TfhkaCommandBuilder($profile, '00', false);

		$this->expectException(\InvalidArgumentException::class);
		$builder->buildCreditNoteHeader('00000015', '08/12/2026', '', 'J-12345678-9', 'Cliente');
	}

	public function testBuildPaymentLinesWithIgtfAppends199(): void
	{
		$profile = TfhkaModelProfile::fromModel('HKA80');
		$builderIgtf = new TfhkaCommandBuilder($profile, '00', true);

		$lines = $builderIgtf->buildPaymentAndCloseLines(array(
			array('slot' => 1, 'amount_ves' => 2000.00, 'is_total_direct' => false),
			array('slot' => 20, 'amount_ves' => 1000.00, 'is_total_direct' => false),
		));

		$this->assertSame(array(
			'201000000200000',
			'220000000100000',
			'199',
		), $lines);

		// Without Flag 50 IGTF, slot 20..24 must be rejected and direct single payment uses 101
		$builderNoIgtf = new TfhkaCommandBuilder($profile, '00', false);
		$directLines = $builderNoIgtf->buildPaymentAndCloseLines(array(
			array('slot' => 1, 'amount_ves' => 3000.00, 'is_total_direct' => true),
		));
		$this->assertSame(array('101'), $directLines);

		$this->expectException(\InvalidArgumentException::class);
		$builderNoIgtf->buildPaymentAndCloseLines(array(
			array('slot' => 20, 'amount_ves' => 1000.00, 'is_total_direct' => false),
		));
	}
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
	exit(TestCase::runStandalone(TfhkaCommandBuilderTest::class));
}
