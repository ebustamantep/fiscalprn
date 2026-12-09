<?php
/* Copyright (C) 2026 SuperAdmin
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    custom/fiscalprn/ajax/fiscal_action.php
 * \ingroup fiscalprn
 * \brief   JSON AJAX endpoint for explicit TFHKA fiscal printing and diagnostics
 */

if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', '1');
}
if (!defined('NOREQUIREHTML')) {
	define('NOREQUIREHTML', '1');
}
if (!defined('NOREQUIREAJAX')) {
	define('NOREQUIREAJAX', '1');
}
if (!defined('NOTOKENRENEWAL')) {
	define('NOTOKENRENEWAL', '1');
}

// Load Dolibarr environment
$res = 0;
if (!$res && !empty($_SERVER['CONTEXT_DOCUMENT_ROOT'])) {
	$res = @include str_replace('..', '', $_SERVER['CONTEXT_DOCUMENT_ROOT']).'/main.inc.php';
}
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
$tmp2 = realpath(__FILE__);
$i = strlen($tmp) - 1;
$j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
	$i--;
	$j--;
}
if (!$res && $i > 0 && file_exists(substr($tmp, 0, ($i + 1)).'/main.inc.php')) {
	$res = @include substr($tmp, 0, ($i + 1)).'/main.inc.php';
}
if (!$res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1))).'/main.inc.php')) {
	$res = @include dirname(substr($tmp, 0, ($i + 1))).'/main.inc.php';
}
if (!$res && file_exists('../../main.inc.php')) {
	$res = @include '../../main.inc.php';
}
if (!$res && file_exists('../../../main.inc.php')) {
	$res = @include '../../../main.inc.php';
}
if (!$res) {
	http_response_code(500);
	header('Content-Type: application/json; charset=UTF-8');
	echo json_encode(array('ok' => false, 'error' => 'Dolibarr environment not found'));
	exit;
}

require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
require_once __DIR__.'/../class/fiscalterminal.class.php';
require_once __DIR__.'/../class/fiscaldocument.class.php';
require_once __DIR__.'/../class/fiscalprintservice.class.php';

header('Content-Type: application/json; charset=UTF-8');

$langs->loadLangs(array('fiscalprn@fiscalprn', 'bills'));

if (!isModEnabled('fiscalprn') || !$user->hasRight('fiscalprn', 'read')) {
	http_response_code(403);
	echo json_encode(array('ok' => false, 'error_code' => 'ERR_FORBIDDEN', 'error' => 'Permission denied'));
	exit;
}

$action = GETPOST('action', 'aZ09');
$factureId = GETPOSTINT('facture_id');
$terminalId = GETPOSTINT('terminal_id');
$posTerminal = GETPOST('pos_terminal', 'aZ09');
if ($posTerminal === '' && !empty($_SESSION['takeposterminal'])) {
	$posTerminal = (string) $_SESSION['takeposterminal'];
}

$terminal = new FiscalTerminal($db);
$termFound = 0;
if ($terminalId > 0) {
	$termFound = $terminal->fetch($terminalId);
} else {
	$termFound = $terminal->fetchForPosTerminal($posTerminal);
}

if ($termFound <= 0 || (int) $terminal->status !== 1) {
	echo json_encode(array(
		'ok' => false,
		'error_code' => 'ERR_NO_TERMINAL',
		'error' => 'No active fiscal terminal configured for POS terminal '.$posTerminal,
	));
	exit;
}

$service = new FiscalPrintService($db);

if ($action === 'print_invoice') {
	if (!$user->hasRight('fiscalprn', 'print')) {
		http_response_code(403);
		echo json_encode(array('ok' => false, 'error_code' => 'ERR_FORBIDDEN', 'error' => 'Missing fiscalprn print permission'));
		exit;
	}
	if ($factureId <= 0) {
		echo json_encode(array('ok' => false, 'error_code' => 'ERR_BAD_INVOICE', 'error' => 'Missing facture_id'));
		exit;
	}
	$invoice = new Facture($db);
	if ($invoice->fetch($factureId) <= 0) {
		echo json_encode(array('ok' => false, 'error_code' => 'ERR_NOT_FOUND', 'error' => 'Invoice not found'));
		exit;
	}
	if ($invoice->entity != $conf->entity) {
		http_response_code(403);
		echo json_encode(array('ok' => false, 'error_code' => 'ERR_ENTITY_MISMATCH', 'error' => 'Entity mismatch'));
		exit;
	}

	$manualAffected = array(
		'fiscal_number' => trim(GETPOST('affected_fiscal_number', 'alphanohtml')),
		'fiscal_date' => trim(GETPOST('affected_fiscal_date', 'alphanohtml')),
		'machine_serial' => trim(GETPOST('affected_machine_serial', 'alphanohtml')),
	);
	$result = $service->printInvoice($invoice, $terminal, $user, $manualAffected);
	$result['terminal_code'] = $terminal->code;
	echo json_encode($result);
	exit;
}

if ($action === 'reprint_copy') {
	if (!$user->hasRight('fiscalprn', 'print')) {
		http_response_code(403);
		echo json_encode(array('ok' => false, 'error_code' => 'ERR_FORBIDDEN', 'error' => 'Missing fiscalprn print permission'));
		exit;
	}
	if ($factureId <= 0) {
		echo json_encode(array('ok' => false, 'error_code' => 'ERR_BAD_INVOICE', 'error' => 'Missing facture_id'));
		exit;
	}
	$invoice = new Facture($db);
	if ($invoice->fetch($factureId) <= 0) {
		echo json_encode(array('ok' => false, 'error_code' => 'ERR_NOT_FOUND', 'error' => 'Invoice not found'));
		exit;
	}
	if ($invoice->entity != $conf->entity) {
		http_response_code(403);
		echo json_encode(array('ok' => false, 'error_code' => 'ERR_ENTITY_MISMATCH', 'error' => 'Entity mismatch'));
		exit;
	}

	$result = $service->reprintCopy($invoice, $terminal, $user);
	$result['terminal_code'] = $terminal->code;
	echo json_encode($result);
	exit;
}

if ($action === 'status') {
	$result = $service->getLiveStatus($terminal);
	$result['terminal_code'] = $terminal->code;
	echo json_encode($result);
	exit;
}

if ($action === 'report_x') {
	if (!$user->hasRight('fiscalprn', 'reports')) {
		http_response_code(403);
		echo json_encode(array('ok' => false, 'error_code' => 'ERR_FORBIDDEN', 'error' => 'Missing fiscalprn reports permission'));
		exit;
	}
	$result = $service->printReportX($terminal, $user);
	$result['terminal_code'] = $terminal->code;
	echo json_encode($result);
	exit;
}

if ($action === 'report_z') {
	if (!$user->hasRight('fiscalprn', 'reports')) {
		http_response_code(403);
		echo json_encode(array('ok' => false, 'error_code' => 'ERR_FORBIDDEN', 'error' => 'Missing fiscalprn reports permission'));
		exit;
	}
	$result = $service->printReportZ($terminal, $user);
	$result['terminal_code'] = $terminal->code;
	echo json_encode($result);
	exit;
}

if ($action === 'open_drawer') {
	if (!$user->hasRight('fiscalprn', 'print')) {
		http_response_code(403);
		echo json_encode(array('ok' => false, 'error_code' => 'ERR_FORBIDDEN', 'error' => 'Missing fiscalprn print permission'));
		exit;
	}
	$result = $service->openDrawer($terminal);
	$result['terminal_code'] = $terminal->code;
	echo json_encode($result);
	exit;
}

if ($action === 'cancel_tx') {
	if (!$user->hasRight('fiscalprn', 'print')) {
		http_response_code(403);
		echo json_encode(array('ok' => false, 'error_code' => 'ERR_FORBIDDEN', 'error' => 'Missing fiscalprn print permission'));
		exit;
	}
	$result = $service->cancelOpenTransaction($terminal);
	$result['terminal_code'] = $terminal->code;
	echo json_encode($result);
	exit;
}

echo json_encode(array(
	'ok' => false,
	'error_code' => 'ERR_UNKNOWN_ACTION',
	'error' => 'Unsupported action: '.$action,
));
