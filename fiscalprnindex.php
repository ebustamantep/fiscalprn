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
 * \file    custom/fiscalprn/fiscalprnindex.php
 * \ingroup fiscalprn
 * \brief   TFHKA Fiscal Console (S1/S3/S5 live status, X/Z reports, cash drawer, document log)
 */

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
if (!$res && file_exists('../main.inc.php')) {
	$res = @include '../main.inc.php';
}
if (!$res && file_exists('../../main.inc.php')) {
	$res = @include '../../main.inc.php';
}
if (!$res && file_exists('../../../main.inc.php')) {
	$res = @include '../../../main.inc.php';
}
if (!$res) {
	die('Include of main fails');
}

require_once __DIR__.'/class/fiscalterminal.class.php';
require_once __DIR__.'/class/fiscaldocument.class.php';
require_once __DIR__.'/class/fiscalprintservice.class.php';

$langs->loadLangs(array('fiscalprn@fiscalprn', 'bills', 'admin'));

if (!isModEnabled('fiscalprn') || !$user->hasRight('fiscalprn', 'read')) {
	accessforbidden();
}

$action = GETPOST('action', 'aZ09');
$terminalId = GETPOSTINT('terminal_id');
$posTerminal = !empty($_SESSION['takeposterminal']) ? (string) $_SESSION['takeposterminal'] : '1';

$terminalObj = new FiscalTerminal($db);
$activeTerminals = $terminalObj->fetchAll(true);

$selectedTerminal = new FiscalTerminal($db);
if ($terminalId > 0) {
	$selectedTerminal->fetch($terminalId);
} else {
	$selectedTerminal->fetchForPosTerminal($posTerminal);
	if ($selectedTerminal->id <= 0 && !empty($activeTerminals)) {
		$selectedTerminal = $activeTerminals[0];
	}
}

$actionResult = null;
$service = new FiscalPrintService($db);

if ($selectedTerminal->id > 0 && !empty($action)) {
	if ($action === 'status') {
		$actionResult = $service->getLiveStatus($selectedTerminal);
	} elseif ($action === 'report_x') {
		if ($user->hasRight('fiscalprn', 'reports')) {
			$actionResult = $service->printReportX($selectedTerminal, $user);
		} else {
			setEventMessages($langs->trans('NotEnoughPermissions'), null, 'errors');
		}
	} elseif ($action === 'report_z') {
		if ($user->hasRight('fiscalprn', 'reports')) {
			$actionResult = $service->printReportZ($selectedTerminal, $user);
		} else {
			setEventMessages($langs->trans('NotEnoughPermissions'), null, 'errors');
		}
	} elseif ($action === 'open_drawer') {
		if ($user->hasRight('fiscalprn', 'print')) {
			$actionResult = $service->openDrawer($selectedTerminal);
		} else {
			setEventMessages($langs->trans('NotEnoughPermissions'), null, 'errors');
		}
	} elseif ($action === 'cancel_tx') {
		if ($user->hasRight('fiscalprn', 'print')) {
			$actionResult = $service->cancelOpenTransaction($selectedTerminal);
		} else {
			setEventMessages($langs->trans('NotEnoughPermissions'), null, 'errors');
		}
	}

	if (is_array($actionResult)) {
		if (!empty($actionResult['ok'])) {
			setEventMessages('Operación fiscal completada correctamente.', null, 'mesgs');
		} else {
			setEventMessages($actionResult['error'] ?? 'Error en operación fiscal.', null, 'errors');
		}
	}
}

$token = newToken();
$hideTop = GETPOSTINT('dol_hide_topmenu');
$hideLeft = GETPOSTINT('dol_hide_leftmenu');
$extraQuery = ($hideTop ? '&dol_hide_topmenu=1' : '').($hideLeft ? '&dol_hide_leftmenu=1' : '');

llxHeader('', $langs->trans('FiscalPrnArea'), '', '', 0, 0, '', '', '', 'mod-fiscalprn page-index');

print load_fiche_titre($langs->trans('FiscalPrnArea'), '', 'fa-print');

// Terminal selector & command buttons
print '<div class="fichecenter">';
print '<form method="get" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'" class="marginbottomonly">';
if ($hideTop) {
	print '<input type="hidden" name="dol_hide_topmenu" value="1">';
}
if ($hideLeft) {
	print '<input type="hidden" name="dol_hide_leftmenu" value="1">';
}
print '<label for="fiscal_term_select"><strong>Terminal Fiscal Activa:</strong></label> ';
print '<select id="fiscal_term_select" name="terminal_id" class="flat" onchange="this.form.submit();">';
if (empty($activeTerminals)) {
	print '<option value="0">-- Sin terminales activas --</option>';
} else {
	foreach ($activeTerminals as $termItem) {
		$sel = ((int) $termItem->id === (int) $selectedTerminal->id) ? ' selected' : '';
		print '<option value="'.((int) $termItem->id).'"'.$sel.'>'.dol_escape_htmltag($termItem->code.' - '.$termItem->label.' ('.$termItem->printer_model.' / '.$termItem->transport_type.')').'</option>';
	}
}
print '</select> ';
if (!empty($user->admin)) {
	print '<a class="button small" href="'.dol_buildpath('/custom/fiscalprn/admin/terminals.php', 1).'">Configurar Terminales</a>';
}
print '</form>';

if ($selectedTerminal->id > 0) {
	$baseActUrl = $_SERVER['PHP_SELF'].'?terminal_id='.((int) $selectedTerminal->id).'&token='.urlencode($token).$extraQuery;
	print '<div class="tabsAction" style="text-align:left;margin-bottom:16px;">';
	print '<a class="butAction" href="'.dol_escape_htmltag($baseActUrl.'&action=status').'"><span class="fa fa-plug"></span> '.dol_escape_htmltag($langs->trans('FiscalPrnTestConnection')).'</a>';
	if ($user->hasRight('fiscalprn', 'reports')) {
		print '<a class="butAction" href="'.dol_escape_htmltag($baseActUrl.'&action=report_x').'"><span class="fa fa-file-alt"></span> '.dol_escape_htmltag($langs->trans('FiscalPrnReportX')).'</a>';
		print '<a class="butActionDelete" href="'.dol_escape_htmltag($baseActUrl.'&action=report_z').'" onclick="return confirm(\'¿Confirmar emisión de CIERRE DIARIO Reporte Z? Esta acción cierra la jornada fiscal en la impresora.\');"><span class="fa fa-lock"></span> '.dol_escape_htmltag($langs->trans('FiscalPrnReportZ')).'</a>';
	}
	if ($user->hasRight('fiscalprn', 'print')) {
		print '<a class="butAction" href="'.dol_escape_htmltag($baseActUrl.'&action=open_drawer').'"><span class="fa fa-cash-register"></span> '.dol_escape_htmltag($langs->trans('FiscalPrnOpenDrawer')).'</a>';
		print '<a class="butAction" href="'.dol_escape_htmltag($baseActUrl.'&action=cancel_tx').'" onclick="return confirm(\'¿Anular documento fiscal abierto (CMD 7)?\');"><span class="fa fa-ban"></span> '.dol_escape_htmltag($langs->trans('FiscalPrnCancelOpenTx')).'</a>';
	}
	print '</div>';
}

// Live status panel if queried
if (is_array($actionResult) && $action === 'status' && !empty($actionResult['ok'])) {
	$s1 = $actionResult['s1'] ?? array();
	$s3 = $actionResult['s3'] ?? array();
	$s5 = $actionResult['s5'] ?? array();
	$fp = $actionResult['fp_status'] ?? array();

	print '<div class="div-table-responsive-no-min">';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre"><th colspan="4">Estado en Vivo Impresora Fiscal</th></tr>';
	print '<tr class="oddeven"><td><strong>Serial Máquina</strong></td><td>'.dol_escape_htmltag((string) ($s1['machine_serial'] ?? '-')).'</td>';
	print '<td><strong>RIF Impresora</strong></td><td>'.dol_escape_htmltag((string) ($s1['rif'] ?? ($s5['rif'] ?? '-'))).'</td></tr>';
	print '<tr class="oddeven"><td><strong>Última Factura</strong></td><td>'.dol_escape_htmltag((string) ($s1['last_invoice_number'] ?? '-')).'</td>';
	print '<td><strong>Última Nota Crédito</strong></td><td>'.dol_escape_htmltag((string) ($s1['last_credit_note_number'] ?? '-')).'</td></tr>';
	print '<tr class="oddeven"><td><strong>Último Reporte Z</strong></td><td>'.dol_escape_htmltag((string) ($s1['last_z_number'] ?? '-')).'</td>';
	print '<td><strong>Flag 50 (IGTF 3%)</strong></td><td>'.dol_escape_htmltag(!empty($s3['flag50_igtf']) ? '01 (Activo)' : '00').'</td></tr>';
	print '<tr class="oddeven"><td><strong>Memoria Auditoría</strong></td><td>'.dol_escape_htmltag((string) ($s5['audit_free_mb'] ?? '-')).' MB libres</td>';
	print '<td><strong>Estado Hardware (STS1/STS2)</strong></td><td>'.dol_escape_htmltag(($fp['sts1'] ?? '-').' / '.($fp['sts2'] ?? '-')).'</td></tr>';
	print '</table></div><br>';
}

// Two columns: Recent Fiscal Documents (left) and Z Report History (right)
print '<div class="fichehalfleft">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<th>Documento</th><th>Tipo</th><th>N° Fiscal</th><th>Serial</th><th class="right">Total Bs.</th><th class="right">IGTF Bs.</th><th>Estado</th>';
print '</tr>';

$sqlDocs = "SELECT d.rowid, d.fk_facture, f.ref as fac_ref, d.doc_type, d.fiscal_number, d.machine_serial, d.total_paid_ves, d.total_igtf_ves, d.status, d.date_printed";
$sqlDocs .= " FROM ".$db->prefix()."fiscalprn_document as d";
$sqlDocs .= " LEFT JOIN ".$db->prefix()."facture as f ON f.rowid = d.fk_facture";
$sqlDocs .= " WHERE d.entity IN (".getEntity('facture').")";
$sqlDocs .= " ORDER BY d.rowid DESC";
$sqlDocs .= $db->plimit(15, 0);
$resDocs = $db->query($sqlDocs);
if ($resDocs && $db->num_rows($resDocs) > 0) {
	while ($objD = $db->fetch_object($resDocs)) {
		print '<tr class="oddeven">';
		$facLink = '<a href="'.dol_buildpath('/compta/facture/card.php?id='.(int) $objD->fk_facture, 1).'">'.dol_escape_htmltag((string) ($objD->fac_ref ?: ('#'.$objD->fk_facture))).'</a>';
		print '<td>'.$facLink.'</td>';
		print '<td>'.dol_escape_htmltag((string) $objD->doc_type).'</td>';
		print '<td><strong>'.dol_escape_htmltag((string) $objD->fiscal_number).'</strong></td>';
		print '<td>'.dol_escape_htmltag((string) $objD->machine_serial).'</td>';
		print '<td class="right">'.price($objD->total_paid_ves).'</td>';
		print '<td class="right">'.price($objD->total_igtf_ves).'</td>';
		print '<td>'.dol_escape_htmltag((string) $objD->status).'</td>';
		print '</tr>';
	}
	$db->free($resDocs);
} else {
	print '<tr class="oddeven"><td colspan="7" class="opacitymedium">Sin documentos fiscales registrados aún.</td></tr>';
}
print '</table>';
print '</div>';

print '<div class="fichehalfright">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<th>Reporte Z</th><th>Serial</th><th>Fecha Impresora</th><th class="right">Ventas Bs.</th><th class="right">IGTF Bs.</th>';
print '</tr>';

$sqlZ = "SELECT rowid, z_number, machine_serial, z_date, total_sales_ves, total_igtf_ves";
$sqlZ .= " FROM ".$db->prefix()."fiscalprn_zreport";
$sqlZ .= " WHERE entity IN (".getEntity('facture').")";
$sqlZ .= " ORDER BY rowid DESC";
$sqlZ .= $db->plimit(15, 0);
$resZ = $db->query($sqlZ);
if ($resZ && $db->num_rows($resZ) > 0) {
	while ($objZ = $db->fetch_object($resZ)) {
		print '<tr class="oddeven">';
		print '<td><strong>Z#'.((int) $objZ->z_number).'</strong></td>';
		print '<td>'.dol_escape_htmltag((string) $objZ->machine_serial).'</td>';
		print '<td>'.dol_print_date($db->jdate($objZ->z_date), 'dayhour').'</td>';
		print '<td class="right">'.price($objZ->total_sales_ves).'</td>';
		print '<td class="right">'.price($objZ->total_igtf_ves).'</td>';
		print '</tr>';
	}
	$db->free($resZ);
} else {
	print '<tr class="oddeven"><td colspan="5" class="opacitymedium">Sin cierres Z registrados aún.</td></tr>';
}
print '</table>';
print '</div>';

print '</div>';

llxFooter();
$db->close();
