<?php
/* Copyright (C) 2026		Edgar Bustamante	<ebustamantep@gmail.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file       fiscalprn/class/protocol/tfhkacommandbuilder.class.php
 * \ingroup    fiscalprn
 * \brief      Builds TFHKA Protocol V8.5.0 ASCII command frames for invoices, credit notes, and payments.
 */

require_once __DIR__.'/tfhkamodelprofile.class.php';

/**
 * Protocol command builder for TFHKA fiscal printers (Venezuela V8.5.0).
 */
class TfhkaCommandBuilder
{
	/** @var TfhkaModelProfile */
	private $profile;

	/** @var string */
	private $flag21;

	/** @var bool */
	private $flag50Igtf;

	/** @var array<string,array<int,string>> */
	private static $itemPrefixes = array(
		'INVOICE' => array(
			0 => ' ',
			1 => '!',
			2 => '"',
			3 => '#',
			4 => '$',
		),
		'CREDIT_NOTE' => array(
			0 => 'd0',
			1 => 'd1',
			2 => 'd2',
			3 => 'd3',
			4 => 'd4',
		),
		'DEBIT_NOTE' => array(
			0 => '`0',
			1 => '`1',
			2 => '`2',
			3 => '`3',
			4 => '`4',
		),
	);

	/**
	 * Constructor.
	 *
	 * @param TfhkaModelProfile $profile    Printer capability profile
	 * @param string            $flag21     Price/quantity digit format flag ('00' or '30')
	 * @param bool              $flag50Igtf True when IGTF 3% foreign currency payments (20..24 + 199) are enabled
	 */
	public function __construct(TfhkaModelProfile $profile, string $flag21 = '00', bool $flag50Igtf = false)
	{
		$flag21 = str_pad(trim($flag21), 2, '0', STR_PAD_LEFT);
		if ($flag21 !== '00' && $flag21 !== '30') {
			throw new \InvalidArgumentException('Unsupported Flag 21 mode: '.$flag21.' (allowed: 00, 30)');
		}
		if ($flag21 === '30' && !$profile->supportsFlag21Extended) {
			throw new \InvalidArgumentException('Printer model '.$profile->modelCode.' does not support Flag 21=30');
		}
		$this->profile = $profile;
		$this->flag21 = $flag21;
		$this->flag50Igtf = $flag50Igtf;
	}

	/**
	 * Sanitize text for safe serial/batch ASCII transmission and truncate to model limit.
	 *
	 * @param string $text   Raw input text
	 * @param int    $maxLen Maximum character length allowed
	 * @return string
	 */
	public function sanitizeText(string $text, int $maxLen): string
	{
		$map = array(
			'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a',
			'Á' => 'A', 'À' => 'A', 'Ä' => 'A', 'Â' => 'A',
			'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
			'É' => 'E', 'È' => 'E', 'Ë' => 'E', 'Ê' => 'E',
			'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i',
			'Í' => 'I', 'Ì' => 'I', 'Ï' => 'I', 'Î' => 'I',
			'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o',
			'Ó' => 'O', 'Ò' => 'O', 'Ö' => 'O', 'Ô' => 'O',
			'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u',
			'Ú' => 'U', 'Ù' => 'U', 'Ü' => 'U', 'Û' => 'U',
			'ñ' => 'n', 'Ñ' => 'N', 'ç' => 'c', 'Ç' => 'C',
			'°' => 'o', 'º' => 'o', 'ª' => 'a', '´' => "'", '`' => "'",
			'“' => "'", '”' => "'", '"' => "'",
		);
		$clean = strtr($text, $map);
		$clean = str_replace(array("\r", "\n", "\t", "\0"), ' ', $clean);
		// Keep printable ASCII 0x20..0x7E
		$clean = preg_replace('/[^\x20-\x7E]/', '', $clean);
		$clean = trim(preg_replace('/\s+/', ' ', (string) $clean));
		if ($maxLen > 0 && strlen($clean) > $maxLen) {
			$clean = substr($clean, 0, $maxLen);
		}
		return $clean;
	}

	/**
	 * Format unit price according to Flag 21 (00: 8 int + 2 dec; 30: 14 int + 2 dec).
	 *
	 * @param float $amountVes Unit price in Bolivares
	 * @return string
	 */
	public function formatPrice(float $amountVes): string
	{
		if ($amountVes < 0) {
			throw new \InvalidArgumentException('Unit price cannot be negative.');
		}
		$cents = (string) ((int) round($amountVes * 100));
		$len = ($this->flag21 === '30') ? 16 : 10;
		if (strlen($cents) > $len) {
			throw new \InvalidArgumentException('Price exceeds Flag 21 digit capacity.');
		}
		return str_pad($cents, $len, '0', STR_PAD_LEFT);
	}

	/**
	 * Format quantity according to Flag 21 (00: 5 int + 3 dec; 30: 14 int + 3 dec).
	 *
	 * @param float $qty Quantity
	 * @return string
	 */
	public function formatQuantity(float $qty): string
	{
		if ($qty <= 0) {
			throw new \InvalidArgumentException('Quantity must be greater than zero.');
		}
		$millis = (string) ((int) round($qty * 1000));
		$len = ($this->flag21 === '30') ? 17 : 8;
		if (strlen($millis) > $len) {
			throw new \InvalidArgumentException('Quantity exceeds Flag 21 digit capacity.');
		}
		return str_pad($millis, $len, '0', STR_PAD_LEFT);
	}

	/**
	 * Build customer identification header lines for an invoice.
	 *
	 * @param string   $rif        Customer RIF or Cedula
	 * @param string   $name       Customer legal name
	 * @param string[] $extraLines Optional additional info lines (i01..i09)
	 * @return string[]
	 */
	public function buildCustomerHeader(string $rif, string $name, array $extraLines = array()): array
	{
		$lines = array();
		$cleanRif = $this->sanitizeText($rif, $this->profile->maxRifLength);
		$cleanName = $this->sanitizeText($name, $this->profile->maxNameLength);
		if ($cleanRif === '') {
			$cleanRif = 'CONTADO';
		}
		if ($cleanName === '') {
			$cleanName = 'CONTADO';
		}
		$lines[] = 'iR*'.$cleanRif;
		$lines[] = 'iS*'.$cleanName;
		$lines = array_merge($lines, $this->buildExtraInfoLines($extraLines));
		return $lines;
	}

	/**
	 * Build mandatory 5-line header for Credit Notes (and Debit Notes) per Manual V8.5.0 p.37.
	 *
	 * @param string   $affectedFiscalNum Affected invoice fiscal number
	 * @param string   $affectedDate      Affected invoice date (DD/MM/YYYY or DD-MM-YYYY)
	 * @param string   $affectedSerial    Affected fiscal printer serial
	 * @param string   $rif               Customer RIF/CI
	 * @param string   $name              Customer legal name
	 * @param string[] $extraLines        Optional additional lines (i01..i09)
	 * @return string[]
	 */
	public function buildCreditNoteHeader(
		string $affectedFiscalNum,
		string $affectedDate,
		string $affectedSerial,
		string $rif,
		string $name,
		array $extraLines = array()
	): array {
		$cleanNum = $this->sanitizeText($affectedFiscalNum, 20);
		$cleanDate = $this->sanitizeText($affectedDate, 14);
		$cleanSerial = $this->sanitizeText($affectedSerial, 14);
		$cleanRif = $this->sanitizeText($rif, $this->profile->maxRifLength);
		$cleanName = $this->sanitizeText($name, $this->profile->maxNameLength);

		if ($cleanNum === '' || $cleanDate === '' || $cleanSerial === '' || $cleanRif === '' || $cleanName === '') {
			throw new \InvalidArgumentException('Credit note requires affected invoice number, date, printer serial, customer RIF, and customer name.');
		}

		$lines = array(
			'iF*'.$cleanNum,
			'iD*'.$cleanDate,
			'iI*'.$cleanSerial,
			'iR*'.$cleanRif,
			'iS*'.$cleanName,
		);
		$lines = array_merge($lines, $this->buildExtraInfoLines($extraLines));
		return $lines;
	}

	/**
	 * Build i01..i09 informational header lines.
	 *
	 * @param string[] $extraLines Lines text
	 * @return string[]
	 */
	private function buildExtraInfoLines(array $extraLines): array
	{
		$out = array();
		$idx = 1;
		foreach ($extraLines as $text) {
			if ($idx > 9) {
				break;
			}
			$clean = $this->sanitizeText((string) $text, $this->profile->maxExtraLineLength);
			if ($clean !== '') {
				$out[] = 'i0'.$idx.$clean;
				$idx++;
			}
		}
		return $out;
	}

	/**
	 * Build item registration line plus optional discount/comment commands.
	 *
	 * @param string $docType         INVOICE | CREDIT_NOTE | DEBIT_NOTE
	 * @param int    $taxSlot         0=Exempt, 1=General(16%), 2=Reduced(8%), 3=Additional(31%), 4=Perceived
	 * @param float  $unitPriceVes    Unit price without VAT in VES
	 * @param float  $qty             Quantity
	 * @param string $description     Item description
	 * @param float  $discountPercent Line discount percentage (0..99.99)
	 * @param string $comment         Optional line comment (placed after item)
	 * @return string[]
	 */
	public function buildItemLines(
		string $docType,
		int $taxSlot,
		float $unitPriceVes,
		float $qty,
		string $description,
		float $discountPercent = 0.0,
		string $comment = ''
	): array {
		$docType = strtoupper($docType);
		if (!isset(self::$itemPrefixes[$docType])) {
			throw new \InvalidArgumentException('Unsupported fiscal document type: '.$docType);
		}
		if ($docType === 'DEBIT_NOTE' && !$this->profile->supportsDebitNote) {
			throw new \InvalidArgumentException('Printer model '.$this->profile->modelCode.' does not support Debit Notes.');
		}
		if ($taxSlot < 0 || $taxSlot > 4) {
			throw new \InvalidArgumentException('Invalid TFHKA tax slot: '.$taxSlot);
		}
		if ($taxSlot === 4 && !$this->profile->supportsTax4Perceived) {
			throw new \InvalidArgumentException('Printer model '.$this->profile->modelCode.' does not support Tax Slot 4.');
		}

		$desc = $this->sanitizeText($description, $this->profile->maxItemDescLength);
		if ($desc === '') {
			$desc = 'Producto';
		}

		$prefix = self::$itemPrefixes[$docType][$taxSlot];
		$lines = array(
			$prefix.$this->formatPrice($unitPriceVes).$this->formatQuantity($qty).$desc,
		);

		if ($discountPercent > 0.0) {
			if ($discountPercent >= 100.0) {
				throw new \InvalidArgumentException('Discount percentage must be less than 100%.');
			}
			$discInt = str_pad((string) ((int) round($discountPercent * 100)), 4, '0', STR_PAD_LEFT);
			$lines[] = 'p-'.$discInt;
		}

		if (trim($comment) !== '') {
			$cleanComment = $this->sanitizeText($comment, $this->profile->maxCommentLength);
			if ($cleanComment !== '') {
				$lines[] = '@'.$cleanComment;
			}
		}

		return $lines;
	}

	/**
	 * Build payment commands (direct 1XX or partial 2XX) and mandatory 199 closure when Flag 50=01.
	 *
	 * @param array<int,array<string,mixed>> $payments List of ['slot' => int, 'amount_ves' => float, 'is_total_direct' => bool]
	 * @return string[]
	 */
	public function buildPaymentAndCloseLines(array $payments): array
	{
		if (empty($payments)) {
			throw new \InvalidArgumentException('At least one payment entry is required to close a fiscal document.');
		}

		$lines = array();
		$singleDirect = (count($payments) === 1 && !empty($payments[0]['is_total_direct']));

		foreach ($payments as $p) {
			$slot = (int) $p['slot'];
			if ($slot < 1 || $slot > 24) {
				throw new \InvalidArgumentException('Invalid TFHKA payment slot: '.$slot);
			}
			if ($slot >= 20 && !$this->flag50Igtf) {
				throw new \InvalidArgumentException('Foreign currency payment slot '.$slot.' requires Flag 50=01 (IGTF enabled).');
			}
			if ($slot > $this->profile->maxPaymentMethods && $slot < 20) {
				throw new \InvalidArgumentException('Payment slot '.$slot.' exceeds model limit.');
			}

			$slotStr = str_pad((string) $slot, 2, '0', STR_PAD_LEFT);
			if ($singleDirect) {
				$lines[] = '1'.$slotStr;
			} else {
				$amountVes = (float) $p['amount_ves'];
				if ($amountVes <= 0) {
					throw new \InvalidArgumentException('Partial payment amount must be positive.');
				}
				$cents = (string) ((int) round($amountVes * 100));
				$len = ($this->flag21 === '30') ? 17 : 12;
				$lines[] = '2'.$slotStr.str_pad($cents, $len, '0', STR_PAD_LEFT);
			}
		}

		// Manual V8.5.0 p.35 & p.82: CMD 199 is mandatory to close any fiscal doc when Flag 50=01
		if ($this->flag50Igtf) {
			$lines[] = '199';
		}

		return $lines;
	}
}
