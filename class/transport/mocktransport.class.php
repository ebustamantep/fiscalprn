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
 * \file       fiscalprn/class/transport/mocktransport.class.php
 * \ingroup    fiscalprn
 * \brief      Deterministic in-memory TFHKA V8.5.0 emulator transport for PHPUnit and dry-run diagnostics.
 */

require_once __DIR__.'/fiscaltransport.interface.php';
require_once dirname(__DIR__).'/protocol/tfhkastatusparser.class.php';

/**
 * In-memory TFHKA fiscal printer simulator for automated tests.
 */
class MockTransport implements FiscalTransportInterface
{
	/** @var string */
	private $lastError = '';

	/** @var bool */
	private $connected = true;

	/** @var int */
	private $statusCode = 4;

	/** @var int */
	private $errorCode = 0;

	/** @var string */
	private $machineSerial = 'Z7C9999988';

	/** @var string */
	private $rif = 'J312171197';

	/** @var bool */
	private $flag50Igtf = false;

	/** @var float */
	private $rate1 = 16.00;

	/** @var float */
	private $rate2 = 8.00;

	/** @var float */
	private $rate3 = 31.00;

	/** @var int */
	private $invoiceCounter = 0;

	/** @var int */
	private $creditNoteCounter = 0;

	/** @var int */
	private $debitNoteCounter = 0;

	/** @var int */
	private $nonFiscalCounter = 0;

	/** @var int */
	private $zCounter = 0;

	/** @var float */
	private $dailySales = 0.0;

	/** @var float */
	private $dailyExempt = 0.0;

	/** @var float */
	private $dailyGenBase = 0.0;

	/** @var float */
	private $dailyGenTax = 0.0;

	/** @var float */
	private $dailyIgtfBase = 0.0;

	/** @var float */
	private $dailyIgtfTax = 0.0;

	/** @var float */
	private $dailyNcExempt = 0.0;

	/** @var float */
	private $dailyNcGenBase = 0.0;

	/** @var float */
	private $dailyNcGenTax = 0.0;

	/** @var int */
	private $openDocType = 0; // 0=none, 1=invoice, 2=credit note, 3=debit note

	/** @var float */
	private $openBaseExempt = 0.0;

	/** @var float */
	private $openBaseGeneral = 0.0;

	/** @var float */
	private $openBaseReduced = 0.0;

	/** @var float */
	private $openTaxGeneral = 0.0;

	/** @var float */
	private $openTaxReduced = 0.0;

	/** @var float */
	private $openItemQty = 0.0;

	/** @var float */
	private $openLastItemNet = 0.0;

	/** @var int */
	private $openLastItemSlot = 0;

	/** @var float */
	private $openPaidNational = 0.0;

	/** @var float */
	private $openPaidForeign = 0.0;

	/** @var int */
	private $openPaymentCount = 0;

	/** @var float */
	private $forcedS2Delta = 0.0;

	/** @var string[] */
	public $sentCommands = array();

	/**
	 * Constructor.
	 *
	 * @param array<string,mixed> $options Optional simulator settings
	 */
	public function __construct(array $options = array())
	{
		if (isset($options['machine_serial'])) {
			$this->machineSerial = (string) $options['machine_serial'];
		}
		if (isset($options['rif'])) {
			$this->rif = (string) $options['rif'];
		}
		if (isset($options['flag50_igtf'])) {
			$this->flag50Igtf = (bool) $options['flag50_igtf'];
		}
		if (isset($options['connected'])) {
			$this->connected = (bool) $options['connected'];
		}
		if (isset($options['status_code'])) {
			$this->statusCode = (int) $options['status_code'];
		}
		if (isset($options['error_code'])) {
			$this->errorCode = (int) $options['error_code'];
		}
		if (isset($options['invoice_counter'])) {
			$this->invoiceCounter = (int) $options['invoice_counter'];
		}
		if (isset($options['credit_note_counter'])) {
			$this->creditNoteCounter = (int) $options['credit_note_counter'];
		}
		if (isset($options['z_counter'])) {
			$this->zCounter = (int) $options['z_counter'];
		}
		if (isset($options['forced_s2_delta'])) {
			$this->forcedS2Delta = (float) $options['forced_s2_delta'];
		}
	}

	/**
	 * {@inheritdoc}
	 */
	public function checkPrinter(): bool
	{
		if (!$this->connected) {
			$this->lastError = 'Mock printer disconnected';
			return false;
		}
		return true;
	}

	/**
	 * {@inheritdoc}
	 */
	public function readFpStatus(): array
	{
		if (!$this->connected) {
			return TfhkaStatusParser::parseFpStatus('0 137');
		}
		return TfhkaStatusParser::parseFpStatus($this->statusCode.' '.$this->errorCode);
	}

	/**
	 * {@inheritdoc}
	 */
	public function sendCmd(string $cmd): bool
	{
		$cmd = rtrim($cmd, "\r\n");
		$this->sentCommands[] = $cmd;

		if (!$this->connected) {
			$this->lastError = 'Mock printer disconnected';
			return false;
		}
		if ($this->errorCode !== 0) {
			$this->lastError = 'Mock printer in error state: '.$this->errorCode;
			return false;
		}

		if ($cmd === '0' || $cmd === 'D' || $cmd === 'I0X') {
			return true;
		}
		if ($cmd === 'I0Z') {
			$this->zCounter++;
			$this->dailySales = 0.0;
			$this->dailyExempt = 0.0;
			$this->dailyGenBase = 0.0;
			$this->dailyGenTax = 0.0;
			$this->dailyIgtfBase = 0.0;
			$this->dailyIgtfTax = 0.0;
			$this->dailyNcExempt = 0.0;
			$this->dailyNcGenBase = 0.0;
			$this->dailyNcGenTax = 0.0;
			return true;
		}
		if ($cmd === '7') {
			if ($this->openPaymentCount > 0) {
				$this->lastError = 'Cannot void document after partial payment';
				return false;
			}
			$this->resetOpenDoc();
			return true;
		}

		// Header commands
		if (strpos($cmd, 'iR*') === 0 || strpos($cmd, 'iS*') === 0 || strpos($cmd, 'iF*') === 0
			|| strpos($cmd, 'iD*') === 0 || strpos($cmd, 'iI*') === 0 || preg_match('/^i0[1-9]/', $cmd)) {
			return true;
		}
		if (strpos($cmd, '@') === 0 || $cmd === '3') {
			return true;
		}

		// Invoice item: space, !, ", #, $
		if (strlen($cmd) >= 19 && in_array($cmd[0], array(' ', '!', '"', '#', '$'), true)) {
			$slotMap = array(' ' => 0, '!' => 1, '"' => 2, '#' => 3, '$' => 4);
			return $this->registerItem(1, $slotMap[$cmd[0]], substr($cmd, 1, 10), substr($cmd, 11, 8));
		}

		// Credit note item: d0..d4
		if (strlen($cmd) >= 20 && $cmd[0] === 'd' && in_array($cmd[1], array('0', '1', '2', '3', '4'), true)) {
			return $this->registerItem(2, (int) $cmd[1], substr($cmd, 2, 10), substr($cmd, 12, 8));
		}

		// Percentage discount: p-PPPP
		if (preg_match('/^p-(\d{4})$/', $cmd, $m)) {
			$pct = ((int) $m[1]) / 10000.0;
			$disc = round($this->openLastItemNet * $pct, 2);
			$this->applySignedToSlot($this->openLastItemSlot, -$disc);
			return true;
		}

		// Direct total payment 101..124
		if (preg_match('/^1(0[1-9]|1[0-9]|2[0-4])$/', $cmd, $m)) {
			$slot = (int) $m[1];
			$payable = $this->computeOpenPayable();
			if ($slot >= 20) {
				if (!$this->flag50Igtf) {
					return false;
				}
				$this->openPaidForeign += $payable;
			} else {
				$this->openPaidNational += $payable;
			}
			$this->openPaymentCount++;
			if (!$this->flag50Igtf) {
				$this->closeOpenDocument();
			}
			return true;
		}

		// Partial payment 2XX + 12 digits
		if (preg_match('/^2(0[1-9]|1[0-9]|2[0-4])(\d{12})$/', $cmd, $m)) {
			$slot = (int) $m[1];
			$amount = round(((int) $m[2]) / 100, 2);
			if ($slot >= 20) {
				if (!$this->flag50Igtf) {
					return false;
				}
				$this->openPaidForeign += $amount;
			} else {
				$this->openPaidNational += $amount;
			}
			$this->openPaymentCount++;
			if (!$this->flag50Igtf && ($this->openPaidNational + $this->openPaidForeign) >= ($this->computeOpenPayable() - 0.001)) {
				$this->closeOpenDocument();
			}
			return true;
		}

		// Mandatory closure 199 when Flag 50=01
		if ($cmd === '199') {
			if ($this->openDocType === 0) {
				return false;
			}
			$this->closeOpenDocument();
			return true;
		}

		// Non-fiscal lines
		if (strpos($cmd, '80') === 0 || strpos($cmd, '810') === 0) {
			if (strpos($cmd, '810') === 0) {
				$this->nonFiscalCounter++;
			}
			return true;
		}

		$this->lastError = 'Unknown mock command: '.$cmd;
		return false;
	}

	/**
	 * {@inheritdoc}
	 */
	public function sendBatch(array $commands): array
	{
		$processed = 0;
		foreach ($commands as $idx => $cmd) {
			if (!$this->sendCmd((string) $cmd)) {
				return array(
					'ok' => false,
					'processed' => $processed,
					'failed_index' => (int) $idx,
					'error' => $this->lastError !== '' ? $this->lastError : 'Command rejected at index '.$idx,
				);
			}
			$processed++;
		}
		return array(
			'ok' => true,
			'processed' => $processed,
			'failed_index' => null,
			'error' => '',
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function uploadStatus(string $code): array
	{
		$code = strtoupper(trim($code));
		if ($code === 'S1') {
			return TfhkaStatusParser::parseS1(array(
				'1',
				number_format($this->dailySales, 2, '.', ''),
				str_pad((string) $this->invoiceCounter, 8, '0', STR_PAD_LEFT),
				(string) $this->invoiceCounter,
				str_pad((string) $this->debitNoteCounter, 8, '0', STR_PAD_LEFT),
				(string) $this->debitNoteCounter,
				str_pad((string) $this->creditNoteCounter, 8, '0', STR_PAD_LEFT),
				(string) $this->creditNoteCounter,
				str_pad((string) $this->nonFiscalCounter, 8, '0', STR_PAD_LEFT),
				(string) $this->nonFiscalCounter,
				'1',
				(string) $this->zCounter,
				$this->rif,
				$this->machineSerial,
				date('H:i:s'),
				date('d-m-y'),
			));
		}
		if ($code === 'S2') {
			$bases = round($this->openBaseExempt + $this->openBaseGeneral + $this->openBaseReduced, 2);
			$taxes = round($this->openTaxGeneral + $this->openTaxReduced, 2);
			$payable = round($bases + $taxes + $this->forcedS2Delta, 2);
			return TfhkaStatusParser::parseS2(array(
				number_format($bases, 2, '.', ''),
				number_format($taxes, 2, '.', ''),
				number_format($this->openItemQty, 3, '.', ''),
				number_format($payable, 2, '.', ''),
				(string) $this->openPaymentCount,
				(string) $this->openDocType,
			));
		}
		if ($code === 'S3') {
			return TfhkaStatusParser::parseS3(array(
				'2',
				number_format($this->rate1, 2, '.', ''),
				'2',
				number_format($this->rate2, 2, '.', ''),
				'2',
				number_format($this->rate3, 2, '.', ''),
				$this->flag50Igtf ? '50=01' : '50=00',
			));
		}
		if ($code === 'S5') {
			return TfhkaStatusParser::parseS5(array(
				$this->rif,
				$this->machineSerial,
				'0001',
				'2048',
				'2040',
				(string) ($this->invoiceCounter + $this->creditNoteCounter + $this->debitNoteCounter),
			));
		}
		return array();
	}

	/**
	 * {@inheritdoc}
	 */
	public function uploadReport(string $code): array
	{
		return TfhkaStatusParser::parseReportXZ(array(
			str_pad((string) $this->zCounter, 4, '0', STR_PAD_LEFT),
			date('d-m-Y'),
			date('H:i:s'),
			str_pad((string) $this->invoiceCounter, 8, '0', STR_PAD_LEFT),
			date('d-m-Y'),
			date('H:i:s'),
			str_pad((string) $this->creditNoteCounter, 8, '0', STR_PAD_LEFT),
			str_pad((string) $this->debitNoteCounter, 8, '0', STR_PAD_LEFT),
			str_pad((string) $this->nonFiscalCounter, 8, '0', STR_PAD_LEFT),
			number_format($this->dailyExempt, 2, '.', ''),
			number_format($this->dailyGenBase, 2, '.', ''),
			number_format($this->dailyGenTax, 2, '.', ''),
			'0.00', '0.00', '0.00', '0.00',
			'0.00', '0.00', '0.00', '0.00', '0.00', '0.00', '0.00',
			number_format($this->dailyNcExempt, 2, '.', ''),
			number_format($this->dailyNcGenBase, 2, '.', ''),
			number_format($this->dailyNcGenTax, 2, '.', ''),
			'0.00', '0.00', '0.00', '0.00',
			number_format($this->dailyIgtfBase, 2, '.', ''),
			number_format($this->dailyIgtfTax, 2, '.', ''),
		));
	}

	/**
	 * {@inheritdoc}
	 */
	public function getLastError(): string
	{
		return $this->lastError;
	}

	/**
	 * Register item into open document accumulators.
	 */
	private function registerItem(int $docType, int $slot, string $priceStr, string $qtyStr): bool
	{
		if (!ctype_digit($priceStr) || !ctype_digit($qtyStr)) {
			$this->lastError = 'Invalid price/quantity format';
			return false;
		}
		$this->openDocType = $docType;
		$this->statusCode = 5;
		$price = ((int) $priceStr) / 100.0;
		$qty = ((int) $qtyStr) / 1000.0;
		$net = round($price * $qty, 2);

		$this->openItemQty += $qty;
		$this->openLastItemNet = $net;
		$this->openLastItemSlot = $slot;
		$this->applySignedToSlot($slot, $net);
		return true;
	}

	/**
	 * Apply positive or negative base amount to a tax slot.
	 */
	private function applySignedToSlot(int $slot, float $net): void
	{
		if ($slot === 0) {
			$this->openBaseExempt = round($this->openBaseExempt + $net, 2);
		} elseif ($slot === 1) {
			$this->openBaseGeneral = round($this->openBaseGeneral + $net, 2);
			$this->openTaxGeneral = round($this->openBaseGeneral * ($this->rate1 / 100.0), 2);
		} elseif ($slot === 2) {
			$this->openBaseReduced = round($this->openBaseReduced + $net, 2);
			$this->openTaxReduced = round($this->openBaseReduced * ($this->rate2 / 100.0), 2);
		}
	}

	/**
	 * Compute open amount payable before IGTF.
	 */
	private function computeOpenPayable(): float
	{
		return round($this->openBaseExempt + $this->openBaseGeneral + $this->openBaseReduced + $this->openTaxGeneral + $this->openTaxReduced + $this->forcedS2Delta, 2);
	}

	/**
	 * Finalize open fiscal document and roll totals into daily accumulators.
	 */
	private function closeOpenDocument(): void
	{
		$docTotal = $this->computeOpenPayable();
		$igtfBase = 0.0;
		$igtfTax = 0.0;
		if ($this->flag50Igtf && $this->openPaidForeign > 0) {
			$igtfBase = min($docTotal, $this->openPaidForeign);
			$igtfTax = round($igtfBase * 0.03, 2);
		}

		if ($this->openDocType === 1) {
			$this->invoiceCounter++;
			$this->dailyExempt = round($this->dailyExempt + $this->openBaseExempt, 2);
			$this->dailyGenBase = round($this->dailyGenBase + $this->openBaseGeneral, 2);
			$this->dailyGenTax = round($this->dailyGenTax + $this->openTaxGeneral, 2);
			$this->dailyIgtfBase = round($this->dailyIgtfBase + $igtfBase, 2);
			$this->dailyIgtfTax = round($this->dailyIgtfTax + $igtfTax, 2);
			$this->dailySales = round($this->dailySales + $docTotal + $igtfTax, 2);
		} elseif ($this->openDocType === 2) {
			$this->creditNoteCounter++;
			$this->dailyNcExempt = round($this->dailyNcExempt + $this->openBaseExempt, 2);
			$this->dailyNcGenBase = round($this->dailyNcGenBase + $this->openBaseGeneral, 2);
			$this->dailyNcGenTax = round($this->dailyNcGenTax + $this->openTaxGeneral, 2);
		} elseif ($this->openDocType === 3) {
			$this->debitNoteCounter++;
		}

		$this->resetOpenDoc();
	}

	/**
	 * Reset open transaction state back to fiscal idle (status 4).
	 */
	private function resetOpenDoc(): void
	{
		$this->openDocType = 0;
		$this->openBaseExempt = 0.0;
		$this->openBaseGeneral = 0.0;
		$this->openBaseReduced = 0.0;
		$this->openTaxGeneral = 0.0;
		$this->openTaxReduced = 0.0;
		$this->openItemQty = 0.0;
		$this->openLastItemNet = 0.0;
		$this->openLastItemSlot = 0;
		$this->openPaidNational = 0.0;
		$this->openPaidForeign = 0.0;
		$this->openPaymentCount = 0;
		$this->statusCode = 4;
	}
}
