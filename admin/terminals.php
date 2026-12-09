<?php
/* Copyright (C) 2026		Edgar Bustamante	<ebustamantep@gmail.com>
 *
 * This program is free software: you can redistribute it and/or modify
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
 * \file    fiscalprn/admin/terminals.php
 * \ingroup fiscalprn
 * \brief   CRUD and live diagnostics for TFHKA fiscal terminals (Local COM and Remote TCP/IP).
 */

$res = 0;
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include str_replace("..", "", $_SERVER["CONTEXT_DOCUMENT_ROOT"])."/main.inc.php";
}
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
$tmp2 = realpath(__FILE__);
$i = strlen($tmp) - 1;
$j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
	$i--;
	$j--;
}
if (!$res && $i > 0 && file_exists(substr($tmp, 0, ($i + 1))."/main.inc.php")) {
	$res = @include substr($tmp, 0, ($i + 1))."/main.inc.php";
}
if (!$res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php")) {
	$res = @include dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once '../lib/fiscalprn.lib.php';
require_once '../class/fiscalterminal.class.php';
require_once '../class/protocol/tfhkamodelprofile.class.php';

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

$langs->loadLangs(array('admin', 'fiscalprn@fiscalprn'));

if (!$user->admin && !$user->hasRight('fiscalprn', 'admin')) {
	accessforbidden();
}

$action = GETPOST('action', 'aZ09');
$id = GETPOSTINT('id');
$backtopage = GETPOST('backtopage', 'alpha');
$testResultHtml = '';

$terminal = new FiscalTerminal($db);
if ($id > 0) {
	$terminal->fetch($id);
}

/*
 * Actions
 */
if ($action === 'save') {
	$editId = GETPOSTINT('term_id');
	$t = new FiscalTerminal($db);
	if ($editId > 0) {
		$t->fetch($editId);
	}
	$t->code = GETPOST('code', 'alphanohtml');
	$t->label = GETPOST('label', 'alphanohtml');
	$t->pos_terminal = GETPOST('pos_terminal', 'alphanohtml');
	$t->transport_type = GETPOST('transport_type', 'aZ09');
	$t->serial_port = GETPOST('serial_port', 'alphanohtml');
	$t->tcp_host = GETPOST('tcp_host', 'alphanohtml');
	$t->tcp_port = GETPOSTINT('tcp_port') > 0 ? GETPOSTINT('tcp_port') : 8090;
	$t->printer_model = GETPOST('printer_model', 'aZ09');
	$t->flag21 = GETPOST('flag21', 'aZ09') ?: '00';
	$t->flag50_igtf = GETPOSTINT('flag50_igtf') ? 1 : 0;
	$t->expected_serial = GETPOST('expected_serial', 'alphanohtml');
	$t->payment_map_json = GETPOST('payment_map_json', 'restricthtml');
	$t->status = GETPOSTINT('status') ? 1 : 0;

	$resSave = ($editId > 0) ? $t->update($user) : $t->create($user);
	if ($resSave > 0) {
		setEventMessages($langs->trans('SetupSaved'), null, 'mesgs');
		header('Location: '.$_SERVER['PHP_SELF']);
		exit;
	} else {
		setEventMessages($t->error, null, 'errors');
	}
} elseif ($action === 'delete' && $terminal->id > 0) {
	if ($terminal->delete($user) > 0) {
		setEventMessages($langs->trans('RecordDeleted'), null, 'mesgs');
		header('Location: '.$_SERVER['PHP_SELF']);
		exit;
	} else {
		setEventMessages($terminal->error, null, 'errors');
	}
} elseif ($action === 'test_conn' && $terminal->id > 0) {
	$transport = $terminal->buildTransport();
	if (!$transport->checkPrinter()) {
		setEventMessages('Error de conexion en '.$terminal->code.': '.$transport->getLastError(), null, 'errors');
	} else {
		$fp = $transport->readFpStatus();
		$s1 = $transport->uploadStatus('S1');
		$s3 = $transport->uploadStatus('S3');
		$s5 = $transport->uploadStatus('S5');
		$testResultHtml = '<div class="info">';
		$testResultHtml .= '<b>Conexión OK ['.$terminal->code.']</b><br>';
		$testResultHtml .= 'Estado: '.dol_escape_htmltag($fp['status_code'].' - '.$fp['status_label']).' | Error: '.dol_escape_htmltag($fp['error_code'].' - '.$fp['error_label']).'<br>';
		if (!empty($s1)) {
			$testResultHtml .= 'Serial S1: <b>'.dol_escape_htmltag($s1['machine_serial']).'</b> | RIF: '.dol_escape_htmltag($s1['rif']).' | Última Factura: '.dol_escape_htmltag($s1['last_invoice']).' | Último Z: '.((int) $s1['z_counter']).'<br>';
		}
		if (!empty($s3)) {
			$testResultHtml .= 'Tasas S3: Tasa 1 = '.dol_escape_htmltag((string) $s3['rate1']).'% (Modo '.$s3['rate1_mode'].'), Tasa 2 = '.dol_escape_htmltag((string) $s3['rate2']).'%<br>';
		}
		if (!empty($s5)) {
			$testResultHtml .= 'Memoria Auditoría S5: '.((int) $s5['audit_free_mb']).' / '.((int) $s5['audit_total_mb']).' MB libres | Documentos: '.((int) $s5['registered_documents']);
		}
		$testResultHtml .= '</div><br>';
	}
} elseif ($action === 'download_agent' && $terminal->id > 0) {
	$distDir = dirname(__DIR__).'/client-agent/dist';
	$safeCode = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $terminal->code);
	$tmpZip = sys_get_temp_dir().'/AgenteFiscalHKA_'.($safeCode ?: $terminal->id).'_'.uniqid().'.zip';
	$zipRes = fiscalprnBuildAgentZip($terminal, $distDir, $tmpZip);
	if (!empty($zipRes['ok']) && file_exists($tmpZip)) {
		$dlName = 'AgenteFiscalHKA_'.($safeCode ?: $terminal->id).'.zip';
		header('Content-Type: application/zip');
		header('Content-Disposition: attachment; filename="'.$dlName.'"');
		header('Content-Length: '.filesize($tmpZip));
		readfile($tmpZip);
		@unlink($tmpZip);
		exit;
	} else {
		setEventMessages($zipRes['error'] ?? 'Failed to build agent package', null, 'errors');
	}
}

/*
 * View
 */
$title = 'FiscalPrnTerminals';
llxHeader('', $langs->trans($title), '', '', 0, 0, '', '', '', 'mod-fiscalprn page-admin');

$linkback = '<a href="'.($backtopage ? $backtopage : DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1').'">'.img_picto($langs->trans('BackToModuleList'), 'back', 'class="pictofixedwidth"').'<span class="hideonsmartphone">'.$langs->trans('BackToModuleList').'</span></a>';
print load_fiche_titre($langs->trans($title), $linkback, 'title_setup');

$head = fiscalprnAdminPrepareHead();
print dol_get_fiche_head($head, 'terminals', $langs->trans('FiscalPrnSetup'), -1, 'fa-print');

if ($testResultHtml !== '') {
	print $testResultHtml;
}

$terminals = $terminal->fetchAll(false);
$catalog = TfhkaModelProfile::getCatalog();

print '<div class="div-table-responsive">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>Código</td><td>Nombre</td><td>Terminal POS</td><td>Transporte</td><td>Destino (COM / TCP)</td><td>Modelo</td><td>IGTF 3%</td><td>Estado</td><td class="right">Acciones</td>';
print '</tr>';

foreach ($terminals as $t) {
	$dest = ($t->transport_type === FiscalTerminal::TRANSPORT_TCP) ? ($t->tcp_host.':'.$t->tcp_port) : (($t->transport_type === FiscalTerminal::TRANSPORT_MOCK) ? 'MOCK' : $t->serial_port);
	print '<tr class="oddeven">';
	print '<td><b>'.dol_escape_htmltag($t->code).'</b></td>';
	print '<td>'.dol_escape_htmltag($t->label).'</td>';
	print '<td>'.($t->pos_terminal !== '' ? dol_escape_htmltag($t->pos_terminal) : '<span class="opacitymedium">General</span>').'</td>';
	print '<td>'.dol_escape_htmltag($t->transport_type).'</td>';
	print '<td><code>'.dol_escape_htmltag($dest).'</code></td>';
	print '<td>'.dol_escape_htmltag($t->printer_model).'</td>';
	print '<td>'.($t->flag50_igtf ? '<span class="badge badge-status4">Activo (199)</span>' : '<span class="badge badge-status8">No</span>').'</td>';
	print '<td>'.($t->status ? '<span class="badge badge-status4">Activo</span>' : '<span class="badge badge-status8">Inactivo</span>').'</td>';
	print '<td class="right nowraponall">';
	print '<a class="butAction small" href="'.$_SERVER['PHP_SELF'].'?action=test_conn&id='.$t->id.'&token='.newToken().'">'.$langs->trans('FiscalPrnTestConnection').'</a> ';
	print '<a class="butAction small" href="'.$_SERVER['PHP_SELF'].'?action=download_agent&id='.$t->id.'&token='.newToken().'">'.$langs->trans('FiscalPrnDownloadAgent').'</a> ';
	print '<a class="butAction small" href="'.$_SERVER['PHP_SELF'].'?action=edit&id='.$t->id.'&token='.newToken().'">'.$langs->trans('Modify').'</a> ';
	print '<a class="butActionDelete small" href="'.$_SERVER['PHP_SELF'].'?action=delete&id='.$t->id.'&token='.newToken().'">'.$langs->trans('Delete').'</a>';
	print '</td>';
	print '</tr>';
}
print '</table>';
print '</div><br>';

$editObj = ($action === 'edit' && $terminal->id > 0) ? $terminal : new FiscalTerminal($db);
print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="save">';
print '<input type="hidden" name="term_id" value="'.((int) $editObj->id).'">';

print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td colspan="2">'.($editObj->id > 0 ? 'Editar Terminal Fiscal: '.dol_escape_htmltag($editObj->code) : 'Nueva Terminal Fiscal').'</td></tr>';
print '<tr class="oddeven"><td class="titlefield">Código único</td><td><input type="text" name="code" required value="'.dol_escape_htmltag($editObj->code).'"></td></tr>';
print '<tr class="oddeven"><td>Nombre descriptivo</td><td><input type="text" name="label" class="minwidth300" required value="'.dol_escape_htmltag($editObj->label).'"></td></tr>';
print '<tr class="oddeven"><td>N° Terminal TakePOS asociado</td><td><input type="text" name="pos_terminal" value="'.dol_escape_htmltag($editObj->pos_terminal).'" placeholder="1 (vacío = por defecto)"></td></tr>';
print '<tr class="oddeven"><td>Modo de Transporte</td><td><select name="transport_type">';
foreach (array(
	FiscalTerminal::TRANSPORT_LOCAL => 'Local Serial CLI (IntTFHKA.exe / tfinulx)',
	FiscalTerminal::TRANSPORT_TCP => 'Remoto TCP/IP (AgenteFiscalHKA en PC Caja)',
	FiscalTerminal::TRANSPORT_MOCK => 'Simulador Interno (Mock sin impresora)',
) as $k => $v) {
	print '<option value="'.$k.'"'.($editObj->transport_type === $k ? ' selected' : '').'>'.$v.'</option>';
}
print '</select></td></tr>';
print '<tr class="oddeven"><td>Puerto Serial (Modo Local)</td><td><input type="text" name="serial_port" value="'.dol_escape_htmltag($editObj->serial_port ?: 'COM99').'"></td></tr>';
print '<tr class="oddeven"><td>Host / IP (Modo Remoto TCP)</td><td><input type="text" name="tcp_host" value="'.dol_escape_htmltag($editObj->tcp_host ?: '127.0.0.1').'"> Puerto: <input type="number" name="tcp_port" value="'.($editObj->tcp_port ?: 8090).'" style="width:90px;"></td></tr>';
print '<tr class="oddeven"><td>Modelo de Impresora</td><td><select name="printer_model">';
foreach ($catalog as $mCode => $mProps) {
	print '<option value="'.$mCode.'"'.($editObj->printer_model === $mCode ? ' selected' : '').'>'.dol_escape_htmltag($mProps['label']).'</option>';
}
print '</select></td></tr>';
print '<tr class="oddeven"><td>Flag 21 (Decimales Precio)</td><td><select name="flag21"><option value="00"'.($editObj->flag21 === '00' ? ' selected' : '').'>00 - Estándar (8 enteros + 2 decimales)</option><option value="30"'.($editObj->flag21 === '30' ? ' selected' : '').'>30 - Extendido (14 enteros + 2 decimales, Familia A)</option></select></td></tr>';
print '<tr class="oddeven"><td>Habilitar IGTF 3% Divisas (Flag 50=01 + CMD 199)</td><td><input type="checkbox" name="flag50_igtf" value="1"'.($editObj->flag50_igtf ? ' checked' : '').'></td></tr>';
print '<tr class="oddeven"><td>Serial Fiscal Esperado (opcional)</td><td><input type="text" name="expected_serial" value="'.dol_escape_htmltag($editObj->expected_serial).'"></td></tr>';
print '<tr class="oddeven"><td>Mapeo JSON Medios de Pago (opcional)</td><td><input type="text" name="payment_map_json" class="minwidth400" value="'.dol_escape_htmltag($editObj->payment_map_json).'" placeholder=\'{"LIQBS_VES":1,"CB_VES":13,"VIR_VES":14,"LIQ_FX":20}\'></td></tr>';
print '<tr class="oddeven"><td>Activa</td><td><input type="checkbox" name="status" value="1"'.(($editObj->id == 0 || $editObj->status) ? ' checked' : '').'></td></tr>';
print '</table>';
print '<div class="center paddingtop"><input type="submit" class="button button-save" value="'.$langs->trans('Save').'"></div>';
print '</form>';

print dol_get_fiche_end();
llxFooter();
$db->close();
