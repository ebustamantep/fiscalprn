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
 * \file       fiscalprn/class/protocol/tfhkastatusparser.class.php
 * \ingroup    fiscalprn
 * \brief      Unified parser for TFHKA status (S1..S5), error codes, and X/Z reports from CLI and TCP transports.
 */

/**
 * Unified parser for TFHKA status and report payloads.
 */
class TfhkaStatusParser
{
	/** @var array<int,string> */
	private static $statusLabels = array(
		0 => 'Estado desconocido',
		1 => 'En modo prueba y en espera',
		2 => 'En modo prueba y emision de documentos fiscales',
		3 => 'En modo prueba y emision de documentos no fiscales',
		4 => 'En modo fiscal y en espera',
		5 => 'En modo fiscal y emision de documentos fiscales',
		6 => 'En modo fiscal y emision de documentos no fiscales',
		7 => 'En modo fiscal, memoria fiscal cercana a carga completa y en espera',
		8 => 'En modo fiscal, memoria fiscal cercana a carga completa y en emision fiscal',
		9 => 'En modo fiscal, memoria fiscal cercana a carga completa y en emision no fiscal',
		10 => 'En modo fiscal, memoria fiscal llena y en espera',
		11 => 'En modo fiscal, memoria fiscal llena y en emision fiscal',
		12 => 'En modo fiscal, memoria fiscal llena y en emision no fiscal',
	);

	/** @var array<int,string> */
	private static $errorLabels = array(
		0 => 'Sin error',
		1 => 'Fin en la entrega de papel',
		2 => 'Error mecanico en la entrega de papel',
		3 => 'Fin de papel y error mecanico',
		80 => 'Comando o valor invalido',
		84 => 'Tasa invalida',
		88 => 'No hay directivas asignadas',
		92 => 'Comando invalido',
		96 => 'Error fiscal',
		100 => 'Error de memoria fiscal',
		108 => 'Memoria fiscal llena',
		112 => 'Buffer completo (requiere reinicio)',
		128 => 'Error en la comunicacion',
		137 => 'No hay respuesta de la impresora',
		144 => 'Error LRC en trama',
		145 => 'Error interno API',
		153 => 'Error en apertura de archivo',
	);

	/**
	 * Parse status & error response from ReadFpStatus (TCP "4 0", "4|Desc|0|Err", or CLI "TRUE 4 0").
	 *
	 * @param string $raw Raw response string
	 * @return array<string,mixed>
	 */
	public static function parseFpStatus(string $raw): array
	{
		$trimmed = trim($raw);
		$statusCode = 0;
		$errorCode = 0;

		if (strpos($trimmed, '|') !== false) {
			$parts = explode('|', $trimmed);
			$statusCode = isset($parts[0]) ? (int) trim($parts[0]) : 0;
			$errorCode = isset($parts[2]) ? (int) trim($parts[2]) : 0;
		} elseif (preg_match('/^(?:TRUE|FALSE)?\s*(\d+)\s+(\d+)/i', $trimmed, $m)) {
			$statusCode = (int) $m[1];
			$errorCode = (int) $m[2];
		} elseif (preg_match('/Status\s*:\s*(\d+).*?Error\s*:\s*(\d+)/i', $trimmed, $m)) {
			$statusCode = (int) $m[1];
			$errorCode = (int) $m[2];
		}

		$readyStates = array(1, 4, 7, 10);
		$fiscalTxStates = array(2, 5, 8, 11);
		$nonFiscalTxStates = array(3, 6, 9, 12);
		$trainingStates = array(1, 2, 3);

		return array(
			'status_code' => $statusCode,
			'error_code' => $errorCode,
			'status_label' => isset(self::$statusLabels[$statusCode]) ? self::$statusLabels[$statusCode] : 'Estado '.$statusCode,
			'error_label' => isset(self::$errorLabels[$errorCode]) ? self::$errorLabels[$errorCode] : 'Error '.$errorCode,
			'is_ready' => in_array($statusCode, $readyStates, true) && $errorCode === 0,
			'is_training_mode' => in_array($statusCode, $trainingStates, true),
			'in_fiscal_tx' => in_array($statusCode, $fiscalTxStates, true),
			'in_non_fiscal_tx' => in_array($statusCode, $nonFiscalTxStates, true),
			'has_error' => ($errorCode !== 0 || $statusCode === 0),
			'raw' => $trimmed,
		);
	}

	/**
	 * Parse S1 status (counters, last invoice/NC/ND, Z counter, RIF, machine serial, clock).
	 *
	 * @param array<int,string>|string $raw Pipe-split array from TCP or fixed-width string from CLI
	 * @return array<string,mixed>
	 */
	public static function parseS1($raw): array
	{
		if (is_array($raw)) {
			return array(
				'cashier' => isset($raw[0]) ? trim((string) $raw[0]) : '',
				'total_daily_sales' => isset($raw[1]) ? self::toFloat((string) $raw[1]) : 0.0,
				'last_invoice' => isset($raw[2]) ? trim((string) $raw[2]) : '',
				'qty_invoices_today' => isset($raw[3]) ? (int) $raw[3] : 0,
				'last_debit_note' => isset($raw[4]) ? trim((string) $raw[4]) : '',
				'qty_debit_notes_today' => isset($raw[5]) ? (int) $raw[5] : 0,
				'last_credit_note' => isset($raw[6]) ? trim((string) $raw[6]) : '',
				'qty_credit_notes_today' => isset($raw[7]) ? (int) $raw[7] : 0,
				'last_non_fiscal' => isset($raw[8]) ? trim((string) $raw[8]) : '',
				'qty_non_fiscal' => isset($raw[9]) ? (int) $raw[9] : 0,
				'audit_reports_counter' => isset($raw[10]) ? (int) $raw[10] : 0,
				'z_counter' => isset($raw[11]) ? (int) $raw[11] : 0,
				'rif' => isset($raw[12]) ? trim((string) $raw[12]) : '',
				'machine_serial' => isset($raw[13]) ? trim((string) $raw[13]) : '',
				'printer_time' => isset($raw[14]) ? trim((string) $raw[14]) : '',
				'printer_date' => isset($raw[15]) ? trim((string) $raw[15]) : '',
			);
		}

		$str = rtrim((string) $raw, "\r\n");
		$len = strlen($str);

		// Family A fixed-width (129 chars, Manual V8.5.0 Table 45 pp.55-56)
		if ($len >= 120) {
			return array(
				'cashier' => trim(substr($str, 2, 2)),
				'total_daily_sales' => self::fixedCentsToFloat(substr($str, 5, 17)),
				'last_invoice' => trim(substr($str, 23, 8)),
				'qty_invoices_today' => (int) substr($str, 32, 5),
				'last_debit_note' => trim(substr($str, 38, 8)),
				'qty_debit_notes_today' => (int) substr($str, 47, 5),
				'last_credit_note' => trim(substr($str, 53, 8)),
				'qty_credit_notes_today' => (int) substr($str, 62, 5),
				'last_non_fiscal' => trim(substr($str, 68, 8)),
				'qty_non_fiscal' => (int) substr($str, 77, 5),
				'z_counter' => (int) substr($str, 83, 4),
				'audit_reports_counter' => (int) substr($str, 88, 4),
				'rif' => trim(substr($str, 93, 11)),
				'machine_serial' => trim(substr($str, 105, 10)),
				'printer_time' => trim(substr($str, 116, 6)),
				'printer_date' => trim(substr($str, 123, 6)),
			);
		}

		// Family B fixed-width (114 chars, Manual V8.5.0 Table 45 pp.54-55)
		return array(
			'cashier' => trim(substr($str, 2, 2)),
			'total_daily_sales' => self::fixedCentsToFloat(substr($str, 5, 17)),
			'last_invoice' => trim(substr($str, 23, 8)),
			'qty_invoices_today' => (int) substr($str, 32, 5),
			'last_debit_note' => '00000000',
			'qty_debit_notes_today' => 0,
			'last_credit_note' => trim(substr($str, 100, 8)),
			'qty_credit_notes_today' => (int) substr($str, 109, 5),
			'last_non_fiscal' => trim(substr($str, 38, 8)),
			'qty_non_fiscal' => (int) substr($str, 47, 5),
			'z_counter' => (int) substr($str, 53, 4),
			'audit_reports_counter' => (int) substr($str, 58, 4),
			'rif' => trim(substr($str, 63, 11)),
			'machine_serial' => trim(substr($str, 75, 10)),
			'printer_time' => trim(substr($str, 86, 6)),
			'printer_date' => trim(substr($str, 93, 6)),
		);
	}

	/**
	 * Parse S2 status (current open fiscal transaction subtotal, tax, and amount payable).
	 *
	 * @param array<int,string>|string $raw Pipe-split array from TCP or fixed-width string from CLI
	 * @return array<string,mixed>
	 */
	public static function parseS2($raw): array
	{
		if (is_array($raw)) {
			return array(
				'subtotal_bases_ves' => isset($raw[0]) ? self::toFloat((string) $raw[0]) : 0.0,
				'subtotal_tax_ves' => isset($raw[1]) ? self::toFloat((string) $raw[1]) : 0.0,
				'quantity_articles' => isset($raw[2]) ? self::toFloat((string) $raw[2]) : 0.0,
				'amount_payable_ves' => isset($raw[3]) ? self::toFloat((string) $raw[3]) : 0.0,
				'payments_made' => isset($raw[4]) ? (int) $raw[4] : 0,
				'doc_type' => isset($raw[5]) ? (int) $raw[5] : 0,
			);
		}

		$str = rtrim((string) $raw, "\r\n");
		$len = strlen($str);

		// Family A (102 chars, Manual Table 46 p.57)
		if ($len >= 95) {
			return array(
				'subtotal_bases_ves' => self::fixedCentsToFloat(substr($str, 3, 17)),
				'subtotal_tax_ves' => self::fixedCentsToFloat(substr($str, 22, 17)),
				'quantity_articles' => round(((float) preg_replace('/[^0-9]/', '', substr($str, 59, 17))) / 1000, 3),
				'amount_payable_ves' => self::fixedCentsToFloat(substr($str, 78, 17)),
				'payments_made' => (int) substr($str, 96, 4),
				'doc_type' => (int) substr($str, 101, 1),
			);
		}

		// Family B (82 chars, Manual Table 46 p.57)
		return array(
			'subtotal_bases_ves' => self::fixedCentsToFloat(substr($str, 3, 13)),
			'subtotal_tax_ves' => self::fixedCentsToFloat(substr($str, 18, 13)),
			'quantity_articles' => round(((float) preg_replace('/[^0-9]/', '', substr($str, 47, 13))) / 1000, 3),
			'amount_payable_ves' => self::fixedCentsToFloat(substr($str, 62, 13)),
			'payments_made' => (int) substr($str, 76, 4),
			'doc_type' => (int) substr($str, 81, 1),
		);
	}

	/**
	 * Parse S3 status (configured VAT rates and system flags).
	 *
	 * @param array<int,string>|string $raw Pipe-split array from TCP or fixed-width string from CLI
	 * @return array<string,mixed>
	 */
	public static function parseS3($raw): array
	{
		if (is_array($raw)) {
			return array(
				'rate1_mode' => isset($raw[0]) ? (int) $raw[0] : 0,
				'rate1' => isset($raw[1]) ? self::toFloat((string) $raw[1]) : 0.0,
				'rate2_mode' => isset($raw[2]) ? (int) $raw[2] : 0,
				'rate2' => isset($raw[3]) ? self::toFloat((string) $raw[3]) : 0.0,
				'rate3_mode' => isset($raw[4]) ? (int) $raw[4] : 0,
				'rate3' => isset($raw[5]) ? self::toFloat((string) $raw[5]) : 0.0,
				'flags_raw' => isset($raw[6]) ? trim((string) $raw[6]) : '',
			);
		}

		$str = rtrim((string) $raw, "\r\n");
		$len = strlen($str);

		$res = array(
			'rate1_mode' => (int) substr($str, 2, 1),
			'rate1' => self::fixedCentsToFloat(substr($str, 3, 4)),
			'rate2_mode' => (int) substr($str, 8, 1),
			'rate2' => self::fixedCentsToFloat(substr($str, 9, 4)),
			'rate3_mode' => (int) substr($str, 14, 1),
			'rate3' => self::fixedCentsToFloat(substr($str, 15, 4)),
			'flags_raw' => ($len >= 154) ? substr($str, 26) : substr($str, 20),
		);
		if ($len >= 154) {
			$res['igtf_mode'] = (int) substr($str, 20, 1);
			$res['igtf_rate'] = self::fixedCentsToFloat(substr($str, 21, 4));
		}
		return $res;
	}

	/**
	 * Parse S5 status (RIF, serial, audit memory capacity).
	 *
	 * @param array<int,string>|string $raw Pipe-split array from TCP or fixed-width string from CLI
	 * @return array<string,mixed>
	 */
	public static function parseS5($raw): array
	{
		if (is_array($raw)) {
			return array(
				'rif' => isset($raw[0]) ? trim((string) $raw[0]) : '',
				'machine_serial' => isset($raw[1]) ? trim((string) $raw[1]) : '',
				'audit_memory_number' => isset($raw[2]) ? trim((string) $raw[2]) : '',
				'audit_total_mb' => isset($raw[3]) ? (int) $raw[3] : 0,
				'audit_free_mb' => isset($raw[4]) ? (int) $raw[4] : 0,
				'registered_documents' => isset($raw[5]) ? (int) $raw[5] : 0,
			);
		}

		$str = rtrim((string) $raw, "\r\n");
		return array(
			'rif' => trim(substr($str, 2, 11)),
			'machine_serial' => trim(substr($str, 14, 10)),
			'audit_memory_number' => trim(substr($str, 25, 4)),
			'audit_total_mb' => (int) substr($str, 30, 4),
			'audit_free_mb' => (int) substr($str, 35, 4),
			'registered_documents' => (int) substr($str, 40, 6),
		);
	}

	/**
	 * Parse U0X / U0Z report data.
	 *
	 * @param array<int,string>|string $raw Pipe-split array from TCP or fixed-width string from CLI
	 * @return array<string,mixed>
	 */
	public static function parseReportXZ($raw): array
	{
		if (is_array($raw)) {
			return array(
				'z_number' => isset($raw[0]) ? (int) $raw[0] : 0,
				'z_date' => isset($raw[1]) ? trim((string) $raw[1]) : '',
				'z_time' => isset($raw[2]) ? trim((string) $raw[2]) : '',
				'last_invoice' => isset($raw[3]) ? trim((string) $raw[3]) : '',
				'last_invoice_date' => isset($raw[4]) ? trim((string) $raw[4]) : '',
				'last_invoice_time' => isset($raw[5]) ? trim((string) $raw[5]) : '',
				'last_credit_note' => isset($raw[6]) ? trim((string) $raw[6]) : '',
				'last_debit_note' => isset($raw[7]) ? trim((string) $raw[7]) : '',
				'last_non_fiscal' => isset($raw[8]) ? trim((string) $raw[8]) : '',
				'exempt_sales_ves' => isset($raw[9]) ? self::toFloat((string) $raw[9]) : 0.0,
				'general_base_ves' => isset($raw[10]) ? self::toFloat((string) $raw[10]) : 0.0,
				'general_tax_ves' => isset($raw[11]) ? self::toFloat((string) $raw[11]) : 0.0,
				'reduced_base_ves' => isset($raw[12]) ? self::toFloat((string) $raw[12]) : 0.0,
				'reduced_tax_ves' => isset($raw[13]) ? self::toFloat((string) $raw[13]) : 0.0,
				'additional_base_ves' => isset($raw[14]) ? self::toFloat((string) $raw[14]) : 0.0,
				'additional_tax_ves' => isset($raw[15]) ? self::toFloat((string) $raw[15]) : 0.0,
				'nc_exempt_ves' => isset($raw[23]) ? self::toFloat((string) $raw[23]) : 0.0,
				'nc_general_base_ves' => isset($raw[24]) ? self::toFloat((string) $raw[24]) : 0.0,
				'nc_general_tax_ves' => isset($raw[25]) ? self::toFloat((string) $raw[25]) : 0.0,
				'igtf_base_ves' => isset($raw[30]) ? self::toFloat((string) $raw[30]) : 0.0,
				'igtf_tax_ves' => isset($raw[31]) ? self::toFloat((string) $raw[31]) : 0.0,
			);
		}

		$str = rtrim((string) $raw, "\r\n");
		$len = strlen($str);

		// Family A extended (362..634 chars, Manual Tables 63 & 65 pp.72-77)
		if ($len >= 360) {
			return array(
				'z_number' => (int) substr($str, 0, 4),
				'z_date' => trim(substr($str, 5, 6)),
				'z_time' => trim(substr($str, 12, 4)),
				'last_invoice' => trim(substr($str, 17, 8)),
				'last_invoice_date' => trim(substr($str, 26, 6)),
				'last_invoice_time' => trim(substr($str, 33, 4)),
				'last_credit_note' => trim(substr($str, 38, 8)),
				'last_debit_note' => trim(substr($str, 47, 8)),
				'last_non_fiscal' => trim(substr($str, 56, 8)),
				'exempt_sales_ves' => self::fixedCentsToFloat(substr($str, 65, 18)),
				'general_base_ves' => self::fixedCentsToFloat(substr($str, 84, 18)),
				'general_tax_ves' => self::fixedCentsToFloat(substr($str, 103, 18)),
				'reduced_base_ves' => self::fixedCentsToFloat(substr($str, 122, 18)),
				'reduced_tax_ves' => self::fixedCentsToFloat(substr($str, 141, 18)),
				'additional_base_ves' => self::fixedCentsToFloat(substr($str, 160, 18)),
				'additional_tax_ves' => self::fixedCentsToFloat(substr($str, 179, 18)),
				'nc_exempt_ves' => ($len >= 349) ? self::fixedCentsToFloat(substr($str, 331, 18)) : 0.0,
				'nc_general_base_ves' => ($len >= 368) ? self::fixedCentsToFloat(substr($str, 350, 18)) : 0.0,
				'nc_general_tax_ves' => ($len >= 387) ? self::fixedCentsToFloat(substr($str, 369, 18)) : 0.0,
				'igtf_base_ves' => ($len >= 482) ? self::fixedCentsToFloat(substr($str, 464, 18)) : 0.0,
				'igtf_tax_ves' => ($len >= 558) ? self::fixedCentsToFloat(substr($str, 540, 18)) : 0.0,
			);
		}

		// Family B (242 chars, Manual Tables 62 & 64 pp.71-75)
		return array(
			'z_number' => (int) substr($str, 0, 4),
			'z_date' => trim(substr($str, 5, 6)),
			'z_time' => '',
			'last_invoice' => trim(substr($str, 12, 8)),
			'last_invoice_date' => trim(substr($str, 21, 6)),
			'last_invoice_time' => trim(substr($str, 28, 4)),
			'last_credit_note' => trim(substr($str, 229, 8)),
			'last_debit_note' => '00000000',
			'last_non_fiscal' => '',
			'exempt_sales_ves' => self::fixedCentsToFloat(substr($str, 33, 13)),
			'general_base_ves' => self::fixedCentsToFloat(substr($str, 47, 13)),
			'general_tax_ves' => self::fixedCentsToFloat(substr($str, 61, 13)),
			'reduced_base_ves' => self::fixedCentsToFloat(substr($str, 75, 13)),
			'reduced_tax_ves' => self::fixedCentsToFloat(substr($str, 89, 13)),
			'additional_base_ves' => self::fixedCentsToFloat(substr($str, 103, 13)),
			'additional_tax_ves' => self::fixedCentsToFloat(substr($str, 117, 13)),
			'nc_exempt_ves' => ($len >= 144) ? self::fixedCentsToFloat(substr($str, 131, 13)) : 0.0,
			'nc_general_base_ves' => ($len >= 158) ? self::fixedCentsToFloat(substr($str, 145, 13)) : 0.0,
			'nc_general_tax_ves' => ($len >= 172) ? self::fixedCentsToFloat(substr($str, 159, 13)) : 0.0,
			'igtf_base_ves' => 0.0,
			'igtf_tax_ves' => 0.0,
		);
	}

	/**
	 * Convert fixed-width integer cents string (e.g. "0000000286207") to float.
	 *
	 * @param string $raw Fixed-width digits
	 * @return float
	 */
	private static function fixedCentsToFloat(string $raw): float
	{
		$digits = preg_replace('/[^0-9]/', '', $raw);
		if ($digits === '' || $digits === null) {
			return 0.0;
		}
		return round(((float) $digits) / 100, 2);
	}

	/**
	 * Parse locale-flexible decimal string ("1.234,56" or "1234.56") to float.
	 *
	 * @param string $raw Numeric text
	 * @return float
	 */
	private static function toFloat(string $raw): float
	{
		$s = trim($raw);
		if ($s === '') {
			return 0.0;
		}
		if (strpos($s, ',') !== false && strpos($s, '.') !== false) {
			if (strrpos($s, ',') > strrpos($s, '.')) {
				$s = str_replace('.', '', $s);
				$s = str_replace(',', '.', $s);
			} else {
				$s = str_replace(',', '', $s);
			}
		} elseif (strpos($s, ',') !== false) {
			$s = str_replace(',', '.', $s);
		}
		return is_numeric($s) ? round((float) $s, 2) : 0.0;
	}
}
