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
 * \file       fiscalprn/class/fiscalprintservice.class.php
 * \ingroup    fiscalprn
 * \brief      Transactional service orchestrating Dolibarr invoices, BCV conversion, S2 reconciliation, and TFHKA printing.
 */

require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT.'/multicurrency/class/multicurrency.class.php';
require_once __DIR__.'/protocol/tfhkamodelprofile.class.php';
require_once __DIR__.'/protocol/tfhkacommandbuilder.class.php';
require_once __DIR__.'/protocol/tfhkastatusparser.class.php';
require_once __DIR__.'/transport/fiscaltransport.interface.php';
require_once __DIR__.'/fiscalterminal.class.php';
require_once __DIR__.'/fiscaldocument.class.php';

/**
 * Orchestrates fiscal document printing, audit copy reprinting, and X/Z reporting.
 */
class FiscalPrintService
{
	/** @var string[] */
	private static $bolivarCodes = array('VEF', 'VES', 'VED');

	/** @var DoliDB */
	private $db;

	/** @var FiscalTransportInterface|null */
	private $injectedTransport = null;

	/**
	 * Constructor.
	 *
	 * @param DoliDB                        $db        Database handler
	 * @param FiscalTransportInterface|null $transport Optional transport override for tests
	 */
	public function __construct($db, ?FiscalTransportInterface $transport = null)
	{
		$this->db = $db;
		$this->injectedTransport = $transport;
	}

	/**
	 * Resolve Bolivar currency code and exchange rate (VES per 1 base currency unit).
	 *
	 * @param Facture $invoice Invoice object
	 * @return array{code:string,rate:float}
	 */
	public function resolveBolivarRate(Facture $invoice): array
	{
		global $conf;

		$mainCurrency = strtoupper((string) $conf->currency);
		if (in_array($mainCurrency, self::$bolivarCodes, true)) {
			return array('code' => $mainCurrency, 'rate' => 1.0);
		}

		$invMcCode = strtoupper((string) $invoice->multicurrency_code);
		if (in_array($invMcCode, self::$bolivarCodes, true) && (float) $invoice->multicurrency_tx > 0) {
			return array('code' => $invMcCode, 'rate' => (float) $invoice->multicurrency_tx);
		}

		$preferred = strtoupper(getDolGlobalString('FISCALPRN_VES_CURRENCY_CODE', 'VEF'));
		$candidates = array_values(array_unique(array_merge(array($preferred), self::$bolivarCodes)));
		if (isModEnabled('multicurrency')) {
			foreach ($candidates as $code) {
				$tmp = MultiCurrency::getIdAndTxFromCode($this->db, $code, dol_now());
				if (!empty($tmp[0]) && !empty($tmp[1]) && (float) $tmp[1] > 0) {
					return array('code' => $code, 'rate' => (float) $tmp[1]);
				}
			}
		}

		$fallback = (float) getDolGlobalString('FISCALPRN_FALLBACK_VES_RATE', '1');
		return array('code' => $preferred, 'rate' => ($fallback > 0 ? $fallback : 1.0));
	}

	/**
	 * Print a validated Dolibarr invoice or credit note on the target fiscal printer.
	 *
	 * @param Facture        $invoice        Validated/paid Dolibarr invoice
	 * @param FiscalTerminal $terminal       Configured fiscal terminal
	 * @param User           $user           Operator user
	 * @param array          $manualAffected Optional manual source invoice metadata for credit notes
	 * @return array<string,mixed>
	 */
	public function printInvoice(Facture $invoice, FiscalTerminal $terminal, User $user, array $manualAffected = array()): array
	{
		if ($invoice->id <= 0 || $invoice->status == Facture::STATUS_DRAFT || $invoice->status == Facture::STATUS_ABANDONED) {
			return $this->fail('ERR_INVALID_STATUS', 'La factura debe estar validada antes de imprimirse fiscalmente.');
		}

		if ((int) $invoice->type === Facture::TYPE_CREDIT_NOTE) {
			$docType = 'CREDIT_NOTE';
		} elseif ((int) $invoice->type === Facture::TYPE_STANDARD || (int) $invoice->type === Facture::TYPE_REPLACEMENT) {
			$docType = 'INVOICE';
		} else {
			return $this->fail('ERR_UNSUPPORTED_TYPE', 'Tipo de documento no soportado para impresion fiscal.');
		}

		// Prevent double fiscalization
		$existing = new FiscalDocument($this->db);
		if ($existing->fetchByInvoice((int) $invoice->id, FiscalDocument::STATUS_PRINTED) > 0) {
			return $this->fail('ERR_ALREADY_PRINTED', 'Este documento ya fue impreso fiscalmente (#'.$existing->fiscal_number.'). Use Copia Fiscal.');
		}

		$transport = $this->getTransport($terminal);
		if (!$transport->checkPrinter()) {
			return $this->fail('ERR_PRINTER_OFFLINE', 'Impresora fiscal no disponible: '.$transport->getLastError());
		}

		$fpStatus = $transport->readFpStatus();
		if (!empty($fpStatus['has_error'])) {
			return $this->fail('ERR_PRINTER_STATE', 'Error en impresora fiscal: '.$fpStatus['error_label'].' ('.$fpStatus['error_code'].')');
		}
		if (!empty($fpStatus['in_fiscal_tx'])) {
			return $this->fail('ERR_OPEN_TRANSACTION', 'La impresora tiene un documento fiscal abierto sin cerrar. Anule o complete antes de continuar.');
		}

		if (empty($invoice->lines)) {
			$invoice->fetch_lines();
		}
		if (empty($invoice->lines)) {
			return $this->fail('ERR_NO_LINES', 'La factura no contiene lineas para imprimir.');
		}

		$rateInfo = $this->resolveBolivarRate($invoice);
		$rateVes = (float) $rateInfo['rate'];
		$codeVes = (string) $rateInfo['code'];

		$profile = TfhkaModelProfile::fromModel($terminal->printer_model);
		$builder = new TfhkaCommandBuilder($profile, $terminal->flag21, ((int) $terminal->flag50_igtf === 1));

		$customer = new Societe($this->db);
		$customer->fetch((int) $invoice->socid);
		$customerRif = $this->extractCustomerRif($customer);
		$rawName = ($customer->id > 0 && trim((string) $customer->name) !== '') ? (string) $customer->name : 'CONTADO';
		$customerName = html_entity_decode($rawName, ENT_QUOTES | ENT_HTML5, 'UTF-8');

		$extraInfo = array();
		if (getDolGlobalInt('FISCALPRN_PRINT_USD_INFO_LINE', 1) && strtoupper((string) $GLOBALS['conf']->currency) === 'USD') {
			$extraInfo[] = 'Ref:'.$invoice->ref.' Tasa:'.number_format($rateVes, 2, '.', '').' USD:'.number_format(abs((float) $invoice->total_ttc), 2, '.', '');
		} else {
			$extraInfo[] = 'Ref Dolibarr: '.$invoice->ref;
		}
		if ($customer->id > 0 && trim((string) $customer->address) !== '') {
			$extraInfo[] = 'Dir: '.trim((string) $customer->address);
		}

		$affectedNum = '';
		$affectedDate = '';
		$affectedSerial = '';
		try {
			if ($docType === 'CREDIT_NOTE') {
				$affected = $this->resolveAffectedInvoiceData($invoice, $manualAffected);
				$affectedNum = $affected['fiscal_number'];
				$affectedDate = $affected['fiscal_date'];
				$affectedSerial = $affected['machine_serial'];
				$headerLines = $builder->buildCreditNoteHeader(
					$affectedNum,
					$affectedDate,
					$affectedSerial,
					$customerRif,
					$customerName,
					$extraInfo
				);
			} else {
				$headerLines = $builder->buildCustomerHeader($customerRif, $customerName, $extraInfo);
			}
		} catch (\InvalidArgumentException $e) {
			return $this->fail('ERR_BAD_HEADER', $e->getMessage());
		}

		// Build item commands
		$itemCommands = array();
		$useBarcode = (getDolGlobalInt('FISCALPRN_PRINT_BARCODE_ON_ITEM', 0) > 0);
		foreach ($invoice->lines as $line) {
			if ((int) $line->special_code === 3) {
				continue; // Ignore subtotal helper lines
			}
			$qty = abs((float) $line->qty);
			if ($qty <= 0) {
				continue;
			}
			$unitPriceBase = abs((float) $line->subprice);
			$unitPriceVes = round($unitPriceBase * $rateVes, 2);
			$taxSlot = $this->mapVatRateToSlot((float) $line->tva_tx);
			$desc = (trim((string) $line->product_label) !== '') ? (string) $line->product_label : dol_string_nohtmltag((string) $line->desc);
			$discPct = max(0.0, (float) $line->remise_percent);

			$builtLines = $builder->buildItemLines($docType, $taxSlot, $unitPriceVes, $qty, $desc, $discPct);
			$itemCommands = array_merge($itemCommands, $builtLines);

			if ($useBarcode && !empty($line->product_barcode) && preg_match('/^\d{12,13}$/', (string) $line->product_barcode)) {
				$itemCommands[] = 'Y'.substr((string) $line->product_barcode, 0, 12);
			}
		}

		if (empty($itemCommands)) {
			return $this->fail('ERR_NO_ITEMS', 'No hay articulos validos para enviar a la impresora.');
		}

		// Phase A: Send header + items
		$bodyCommands = array_merge($headerLines, $itemCommands);
		$batchBody = $transport->sendBatch($bodyCommands);
		if (empty($batchBody['ok'])) {
			$transport->sendCmd('7'); // Best-effort void before payment
			$this->recordAudit($invoice, $terminal, $user, $docType, $codeVes, $rateVes, 0.0, 0.0, 0.0, 0.0, '', '', '', $affectedNum, $affectedDate, $affectedSerial, $bodyCommands, $batchBody['error'], FiscalDocument::STATUS_ERROR);
			return $this->fail('ERR_SEND_ITEMS', 'Error enviando articulos a impresora fiscal: '.$batchBody['error']);
		}

		// Phase B: Query S2 to reconcile exact payable amount in VES
		$s2 = $transport->uploadStatus('S2');
		$s2Bases = isset($s2['subtotal_bases_ves']) ? (float) $s2['subtotal_bases_ves'] : round(abs((float) $invoice->total_ht) * $rateVes, 2);
		$s2Taxes = isset($s2['subtotal_tax_ves']) ? (float) $s2['subtotal_tax_ves'] : round(abs((float) $invoice->total_tva) * $rateVes, 2);
		$s2Payable = isset($s2['amount_payable_ves']) && (float) $s2['amount_payable_ves'] > 0
			? (float) $s2['amount_payable_ves']
			: round($s2Bases + $s2Taxes, 2);

		$paymentsPlan = $this->buildReconciledPayments($invoice, $terminal, $rateVes, $s2Payable);
		try {
			$paymentCommands = $builder->buildPaymentAndCloseLines($paymentsPlan['lines']);
		} catch (\InvalidArgumentException $e) {
			$transport->sendCmd('7');
			return $this->fail('ERR_PAYMENT_BUILD', $e->getMessage());
		}

		$batchPay = $transport->sendBatch($paymentCommands);
		$allCommands = array_merge($bodyCommands, $paymentCommands);
		if (empty($batchPay['ok'])) {
			$this->recordAudit($invoice, $terminal, $user, $docType, $codeVes, $rateVes, $s2Bases, $s2Taxes, 0.0, 0.0, '', '', '', $affectedNum, $affectedDate, $affectedSerial, $allCommands, $batchPay['error'], FiscalDocument::STATUS_ERROR);
			return $this->fail('ERR_SEND_PAYMENTS', 'Error cerrando pagos en impresora fiscal: '.$batchPay['error']);
		}

		// Phase C: Wait briefly for printer ready and capture fiscal number + serial from S1
		$s1 = $this->waitAndReadS1($transport);
		$fiscalNumber = ($docType === 'CREDIT_NOTE')
			? (string) ($s1['last_credit_note'] ?? '')
			: (string) ($s1['last_invoice'] ?? '');
		$machineSerial = (string) ($s1['machine_serial'] ?? $terminal->expected_serial);
		$printerRif = (string) ($s1['rif'] ?? '');
		$zNumber = (int) ($s1['z_counter'] ?? 0);

		$igtfVes = 0.0;
		if ((int) $terminal->flag50_igtf === 1 && $paymentsPlan['foreign_ves'] > 0) {
			$igtfBase = min($s2Payable, $paymentsPlan['foreign_ves']);
			$igtfVes = round($igtfBase * 0.03, 2);
		}
		$totalPaidVes = round($paymentsPlan['total_ves'] + $igtfVes, 2);

		$docId = $this->recordAudit(
			$invoice,
			$terminal,
			$user,
			$docType,
			$codeVes,
			$rateVes,
			$s2Bases,
			$s2Taxes,
			$igtfVes,
			$totalPaidVes,
			$fiscalNumber,
			$machineSerial,
			$printerRif,
			$affectedNum,
			$affectedDate,
			$affectedSerial,
			$allCommands,
			'OK',
			FiscalDocument::STATUS_PRINTED,
			$zNumber
		);

		// Sync invoice extrafields
		$invoice->array_options['options_fiscalprn_num'] = $fiscalNumber;
		$invoice->array_options['options_fiscalprn_serial'] = $machineSerial;
		$invoice->array_options['options_fiscalprn_z'] = $zNumber;
		$invoice->array_options['options_fiscalprn_status'] = FiscalDocument::STATUS_PRINTED;
		$invoice->insertExtraFields();

		return array(
			'ok' => true,
			'document_id' => $docId,
			'doc_type' => $docType,
			'fiscal_number' => $fiscalNumber,
			'machine_serial' => $machineSerial,
			'printer_rif' => $printerRif,
			'z_number' => $zNumber,
			'currency_code_ves' => $codeVes,
			'currency_rate_ves' => $rateVes,
			'total_base_ves' => $s2Bases,
			'total_tax_ves' => $s2Taxes,
			'total_igtf_ves' => $igtfVes,
			'total_paid_ves' => $totalPaidVes,
		);
	}

	/**
	 * Reprint an already-fiscalized invoice or credit note from audit memory (RF / RC).
	 *
	 * @param Facture        $invoice  Dolibarr invoice
	 * @param FiscalTerminal $terminal Terminal
	 * @param User           $user     Operator
	 * @return array<string,mixed>
	 */
	public function reprintCopy(Facture $invoice, FiscalTerminal $terminal, User $user): array
	{
		$doc = new FiscalDocument($this->db);
		if ($doc->fetchByInvoice((int) $invoice->id, FiscalDocument::STATUS_PRINTED) <= 0) {
			return $this->fail('ERR_NOT_PRINTED', 'El documento no ha sido impreso fiscalmente aun.');
		}
		$numDigits = preg_replace('/[^0-9]/', '', $doc->fiscal_number);
		if ($numDigits === '') {
			return $this->fail('ERR_INVALID_FISCAL_NUM', 'Numero fiscal invalido para reimpresion.');
		}
		$padded = str_pad($numDigits, 7, '0', STR_PAD_LEFT);
		$prefix = ($doc->doc_type === 'CREDIT_NOTE') ? 'RC' : 'RF';
		$cmd = $prefix.$padded.$padded;

		$transport = $this->getTransport($terminal);
		if (!$transport->checkPrinter()) {
			return $this->fail('ERR_PRINTER_OFFLINE', $transport->getLastError());
		}
		if (!$transport->sendCmd($cmd)) {
			return $this->fail('ERR_REPRINT_FAILED', 'Fallo reimpresion fiscal: '.$transport->getLastError());
		}
		return array(
			'ok' => true,
			'fiscal_number' => $doc->fiscal_number,
			'command' => $cmd,
		);
	}

	/**
	 * Print daily X report (non-closing).
	 *
	 * @param FiscalTerminal $terminal Terminal
	 * @param User           $user     Operator
	 * @return array<string,mixed>
	 */
	public function printReportX(FiscalTerminal $terminal, User $user): array
	{
		$transport = $this->getTransport($terminal);
		if (!$transport->checkPrinter()) {
			return $this->fail('ERR_PRINTER_OFFLINE', $transport->getLastError());
		}
		$report = $transport->uploadReport('U0X');
		if (!$transport->sendCmd('I0X')) {
			return $this->fail('ERR_REPORT_X', 'No se pudo imprimir Reporte X: '.$transport->getLastError());
		}
		return array('ok' => true, 'report' => $report);
	}

	/**
	 * Execute daily Z closure and persist totals into llx_fiscalprn_zreport.
	 *
	 * @param FiscalTerminal $terminal Terminal
	 * @param User           $user     Operator
	 * @return array<string,mixed>
	 */
	public function printReportZ(FiscalTerminal $terminal, User $user): array
	{
		global $conf;

		$transport = $this->getTransport($terminal);
		if (!$transport->checkPrinter()) {
			return $this->fail('ERR_PRINTER_OFFLINE', $transport->getLastError());
		}
		$fpStatus = $transport->readFpStatus();
		if (!empty($fpStatus['in_fiscal_tx'])) {
			return $this->fail('ERR_OPEN_TRANSACTION', 'Hay una transaccion fiscal abierta; cierre o anule antes del Reporte Z.');
		}

		// Capture daily accumulators before Z resets working memory, then issue I0Z
		$preReport = $transport->uploadReport('U0X');
		if (!$transport->sendCmd('I0Z')) {
			return $this->fail('ERR_REPORT_Z', 'Fallo al emitir Reporte Z: '.$transport->getLastError());
		}

		$s1 = $this->waitAndReadS1($transport);
		$zNumber = (int) ($s1['z_counter'] ?? ($preReport['z_number'] ?? 0));
		$serial = (string) ($s1['machine_serial'] ?? $terminal->expected_serial);
		$rif = (string) ($s1['rif'] ?? '');
		$lastInv = (string) ($s1['last_invoice'] ?? ($preReport['last_invoice'] ?? ''));
		$lastNc = (string) ($s1['last_credit_note'] ?? ($preReport['last_credit_note'] ?? ''));

		$exempt = (float) ($preReport['exempt_sales_ves'] ?? 0.0);
		$genBase = (float) ($preReport['general_base_ves'] ?? 0.0);
		$genTax = (float) ($preReport['general_tax_ves'] ?? 0.0);
		$redBase = (float) ($preReport['reduced_base_ves'] ?? 0.0);
		$redTax = (float) ($preReport['reduced_tax_ves'] ?? 0.0);
		$igtfBase = (float) ($preReport['igtf_base_ves'] ?? 0.0);
		$igtfTax = (float) ($preReport['igtf_tax_ves'] ?? 0.0);
		$ncTotal = (float) (($preReport['nc_exempt_ves'] ?? 0.0) + ($preReport['nc_general_base_ves'] ?? 0.0) + ($preReport['nc_general_tax_ves'] ?? 0.0));

		$sql = "INSERT INTO ".$this->db->prefix()."fiscalprn_zreport (";
		$sql .= "entity, fk_terminal, z_number, machine_serial, printer_rif, last_invoice, last_credit_note,";
		$sql .= " exempt_sales_ves, general_base_ves, general_tax_ves, reduced_base_ves, reduced_tax_ves,";
		$sql .= " igtf_base_ves, igtf_tax_ves, nc_total_ves, raw_payload, fk_user_author, date_closed";
		$sql .= ") VALUES (";
		$sql .= ((int) $conf->entity).", ".((int) $terminal->id).", ".((int) $zNumber).",";
		$sql .= " '".$this->db->escape($serial)."', '".$this->db->escape($rif)."',";
		$sql .= " '".$this->db->escape($lastInv)."', '".$this->db->escape($lastNc)."',";
		$sql .= " ".$exempt.", ".$genBase.", ".$genTax.", ".$redBase.", ".$redTax.",";
		$sql .= " ".$igtfBase.", ".$igtfTax.", ".$ncTotal.",";
		$sql .= " '".$this->db->escape((string) json_encode($preReport))."',";
		$sql .= " ".((int) $user->id).", '".$this->db->idate(dol_now())."'";
		$sql .= ")";
		$this->db->query($sql);

		return array(
			'ok' => true,
			'z_number' => $zNumber,
			'machine_serial' => $serial,
			'report' => $preReport,
		);
	}

	/**
	 * Open cash drawer connected to the fiscal printer (CMD 0).
	 */
	public function openDrawer(FiscalTerminal $terminal): array
	{
		$transport = $this->getTransport($terminal);
		if (!$transport->checkPrinter()) {
			return $this->fail('ERR_PRINTER_OFFLINE', $transport->getLastError());
		}
		if (!$transport->sendCmd('0')) {
			return $this->fail('ERR_DRAWER', $transport->getLastError());
		}
		return array('ok' => true);
	}

	/**
	 * Void an open fiscal transaction (CMD 7).
	 */
	public function cancelOpenTransaction(FiscalTerminal $terminal): array
	{
		$transport = $this->getTransport($terminal);
		if (!$transport->checkPrinter()) {
			return $this->fail('ERR_PRINTER_OFFLINE', $transport->getLastError());
		}
		if (!$transport->sendCmd('7')) {
			return $this->fail('ERR_CANCEL_TX', $transport->getLastError());
		}
		return array('ok' => true);
	}

	/**
	 * Read live printer status (ReadFpStatus, S1, S3, S5).
	 */
	public function getLiveStatus(FiscalTerminal $terminal): array
	{
		$transport = $this->getTransport($terminal);
		if (!$transport->checkPrinter()) {
			return $this->fail('ERR_PRINTER_OFFLINE', $transport->getLastError());
		}
		return array(
			'ok' => true,
			'fp_status' => $transport->readFpStatus(),
			's1' => $transport->uploadStatus('S1'),
			's3' => $transport->uploadStatus('S3'),
			's5' => $transport->uploadStatus('S5'),
		);
	}

	/**
	 * Resolve transport (test override or terminal configured transport).
	 */
	private function getTransport(FiscalTerminal $terminal): FiscalTransportInterface
	{
		if ($this->injectedTransport !== null) {
			return $this->injectedTransport;
		}
		return $terminal->buildTransport();
	}

	/**
	 * Map Dolibarr VAT percentage to TFHKA tax slot (0=Exempt, 1=General 16%, 2=Reduced 8%, 3=Additional 31%).
	 */
	private function mapVatRateToSlot(float $vatRate): int
	{
		if ($vatRate <= 0.001) {
			return 0;
		}
		if (abs($vatRate - 8.0) < 0.5) {
			return 2;
		}
		if (abs($vatRate - 31.0) < 0.5) {
			return 3;
		}
		return 1;
	}

	/**
	 * Extract Venezuelan RIF/CI from Dolibarr Societe object.
	 */
	private function extractCustomerRif(Societe $soc): string
	{
		if ($soc->id <= 0) {
			return 'CONTADO';
		}
		foreach (array($soc->idprof1, $soc->tva_intra, $soc->idprof2) as $candidate) {
			$val = trim((string) $candidate);
			if ($val !== '') {
				return $val;
			}
		}
		return 'V-00000000';
	}

	/**
	 * Resolve affected invoice fiscal number, date, and machine serial for Credit Notes.
	 *
	 * @return array{fiscal_number:string,fiscal_date:string,machine_serial:string}
	 */
	private function resolveAffectedInvoiceData(Facture $creditNote, array $manualAffected): array
	{
		$num = isset($manualAffected['fiscal_number']) ? trim((string) $manualAffected['fiscal_number']) : '';
		$date = isset($manualAffected['fiscal_date']) ? trim((string) $manualAffected['fiscal_date']) : '';
		$serial = isset($manualAffected['machine_serial']) ? trim((string) $manualAffected['machine_serial']) : '';

		if (($num === '' || $date === '' || $serial === '') && (int) $creditNote->fk_facture_source > 0) {
			$srcDoc = new FiscalDocument($this->db);
			if ($srcDoc->fetchByInvoice((int) $creditNote->fk_facture_source, FiscalDocument::STATUS_PRINTED) > 0) {
				if ($num === '') {
					$num = $srcDoc->fiscal_number;
				}
				if ($date === '') {
					$date = dol_print_date($srcDoc->date_printed, '%d/%m/%Y');
				}
				if ($serial === '') {
					$serial = $srcDoc->machine_serial;
				}
			}
		}

		return array(
			'fiscal_number' => $num,
			'fiscal_date' => $date,
			'machine_serial' => $serial,
		);
	}

	/**
	 * Build reconciled payment entries in VES matching S2 amount payable.
	 *
	 * @return array{lines:array<int,array<string,mixed>>,total_ves:float,foreign_ves:float}
	 */
	private function buildReconciledPayments(Facture $invoice, FiscalTerminal $terminal, float $rateVes, float $s2PayableVes): array
	{
		global $conf;

		$sql = "SELECT pf.amount AS amount_main, pf.multicurrency_amount, cp.code AS pay_code, p.fk_bank, ba.currency_code AS bank_currency";
		$sql .= " FROM ".$this->db->prefix()."paiement_facture AS pf";
		$sql .= " JOIN ".$this->db->prefix()."paiement AS p ON p.rowid = pf.fk_paiement";
		$sql .= " LEFT JOIN ".$this->db->prefix()."c_paiement AS cp ON cp.id = p.fk_paiement";
		$sql .= " LEFT JOIN ".$this->db->prefix()."bank AS b ON b.rowid = p.fk_bank";
		$sql .= " LEFT JOIN ".$this->db->prefix()."bank_account AS ba ON ba.rowid = b.fk_account";
		$sql .= " WHERE pf.fk_facture = ".((int) $invoice->id);
		$sql .= " ORDER BY p.datep ASC, p.rowid ASC";

		$rows = array();
		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$payCode = strtoupper(trim((string) $obj->pay_code));
				$hasBank = ((int) $obj->fk_bank > 0);
				if ($hasBank) {
					$bankCur = strtoupper(trim((string) ($obj->bank_currency ?: $conf->currency)));
				} else {
					$bankCur = ($payCode === 'LIQBS') ? 'VEF' : strtoupper((string) $conf->currency);
				}
				$isForeign = !in_array($bankCur, self::$bolivarCodes, true);
				if (!$isForeign && strtoupper((string) $invoice->multicurrency_code) === $bankCur && (float) $obj->multicurrency_amount > 0) {
					$amtVes = round((float) $obj->multicurrency_amount, 2);
				} else {
					$amtVes = round((float) $obj->amount_main * $rateVes, 2);
				}
				$slot = $terminal->resolvePaymentSlot($payCode, $isForeign);
				$rows[] = array(
					'slot' => $slot,
					'amount_ves' => $amtVes,
					'is_foreign' => $isForeign,
				);
			}
		}

		// Backoffice unpaid invoice or Credit Note without payments: settle with default slot 01 for full S2 amount
		if (empty($rows)) {
			$defaultSlot = $terminal->resolvePaymentSlot('LIQBS', false);
			return array(
				'lines' => array(
					array(
						'slot' => $defaultSlot,
						'amount_ves' => $s2PayableVes,
						'is_total_direct' => ((int) $terminal->flag50_igtf === 0),
					),
				),
				'total_ves' => $s2PayableVes,
				'foreign_ves' => 0.0,
			);
		}

		// Reconcile small rounding drift (Dolibarr vs printer S2) onto the last payment line (prefer national currency slot)
		$sumPayments = 0.0;
		foreach ($rows as $r) {
			$sumPayments = round($sumPayments + $r['amount_ves'], 2);
		}
		$delta = round($s2PayableVes - $sumPayments, 2);
		if (abs($delta) > 0 && abs($delta) <= 0.50) {
			$adjustIdx = count($rows) - 1;
			foreach ($rows as $i => $r) {
				if (!$r['is_foreign']) {
					$adjustIdx = $i;
				}
			}
			$candidate = round($rows[$adjustIdx]['amount_ves'] + $delta, 2);
			if ($candidate > 0) {
				$rows[$adjustIdx]['amount_ves'] = $candidate;
			}
		}

		$lines = array();
		$totalVes = 0.0;
		$foreignVes = 0.0;
		$isSingle = (count($rows) === 1);
		foreach ($rows as $r) {
			$lines[] = array(
				'slot' => $r['slot'],
				'amount_ves' => $r['amount_ves'],
				'is_total_direct' => ($isSingle && (int) $terminal->flag50_igtf === 0),
			);
			$totalVes = round($totalVes + $r['amount_ves'], 2);
			if ($r['is_foreign']) {
				$foreignVes = round($foreignVes + $r['amount_ves'], 2);
			}
		}

		return array(
			'lines' => $lines,
			'total_ves' => $totalVes,
			'foreign_ves' => $foreignVes,
		);
	}

	/**
	 * Poll printer status briefly until ready after closing document or Z report, then upload S1.
	 *
	 * @return array<string,mixed>
	 */
	private function waitAndReadS1(FiscalTransportInterface $transport): array
	{
		for ($i = 0; $i < 10; $i++) {
			$st = $transport->readFpStatus();
			if (!empty($st['is_ready']) || !empty($st['has_error'])) {
				break;
			}
			usleep(200000);
		}
		return $transport->uploadStatus('S1');
	}

	/**
	 * Save audit record to llx_fiscalprn_document.
	 */
	private function recordAudit(
		Facture $invoice,
		FiscalTerminal $terminal,
		User $user,
		string $docType,
		string $codeVes,
		float $rateVes,
		float $baseVes,
		float $taxVes,
		float $igtfVes,
		float $paidVes,
		string $fiscalNumber,
		string $machineSerial,
		string $printerRif,
		string $affectedNum,
		string $affectedDate,
		string $affectedSerial,
		array $commands,
		string $responseLog,
		string $status,
		int $zNumber = 0
	): int {
		$doc = new FiscalDocument($this->db);
		$doc->fk_facture = (int) $invoice->id;
		$doc->fk_terminal = (int) $terminal->id;
		$doc->doc_type = $docType;
		$doc->fiscal_number = $fiscalNumber;
		$doc->machine_serial = $machineSerial;
		$doc->printer_rif = $printerRif;
		$doc->z_number = $zNumber;
		$doc->currency_code_ves = $codeVes;
		$doc->currency_rate_ves = $rateVes;
		$doc->total_base_ves = $baseVes;
		$doc->total_tax_ves = $taxVes;
		$doc->total_igtf_ves = $igtfVes;
		$doc->total_paid_ves = $paidVes;
		$doc->affected_fiscal_number = $affectedNum;
		$doc->affected_fiscal_date = $affectedDate;
		$doc->affected_machine_serial = $affectedSerial;
		$doc->raw_commands = implode("\n", $commands);
		$doc->response_log = $responseLog;
		$doc->status = $status;
		$doc->fk_user_author = (int) $user->id;
		$doc->date_printed = dol_now();
		return $doc->create($user);
	}

	/**
	 * Format standardized error response.
	 *
	 * @return array{ok:false,error_code:string,error:string}
	 */
	private function fail(string $errorCode, string $message): array
	{
		return array(
			'ok' => false,
			'error_code' => $errorCode,
			'error' => $message,
		);
	}
}
