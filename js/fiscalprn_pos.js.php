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
 * \file    custom/fiscalprn/js/fiscalprn_pos.js.php
 * \ingroup fiscalprn
 * \brief   TakePOS client-side handlers for explicit fiscal printing & console modal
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
if (!$res && file_exists('../../main.inc.php')) {
	$res = @include '../../main.inc.php';
}
if (!$res && file_exists('../../../main.inc.php')) {
	$res = @include '../../../main.inc.php';
}

header('Content-Type: application/javascript; charset=UTF-8');

$ajaxUrl = dol_buildpath('/custom/fiscalprn/ajax/fiscal_action.php', 1);
$consoleUrl = dol_buildpath('/custom/fiscalprn/fiscalprnindex.php', 1);
$token = function_exists('newToken') ? newToken() : '';
$posTerminal = !empty($_SESSION['takeposterminal']) ? (string) $_SESSION['takeposterminal'] : '1';
?>
(function (w, $) {
	'use strict';

	var FISCALPRN_AJAX_URL = <?php echo json_encode($ajaxUrl); ?>;
	var FISCALPRN_CONSOLE_URL = <?php echo json_encode($consoleUrl); ?>;
	var FISCALPRN_TOKEN = <?php echo json_encode($token); ?>;
	var FISCALPRN_TERMINAL = <?php echo json_encode($posTerminal); ?>;
	var fiscalBusy = false;

	function notifyMessage(msg, isError) {
		if (typeof $.jnotify === 'function') {
			$.jnotify(msg, isError ? 'error' : 'ok');
			return;
		}
		if (isError) {
			w.alert('Error Fiscal TFHKA:\n' + msg);
		} else {
			w.alert(msg);
		}
	}

	function callFiscalEndpoint(payload, onDone) {
		if (fiscalBusy) {
			return;
		}
		fiscalBusy = true;
		payload.token = FISCALPRN_TOKEN;
		payload.pos_terminal = FISCALPRN_TERMINAL;

		$.ajax({
			url: FISCALPRN_AJAX_URL,
			type: 'POST',
			dataType: 'json',
			data: payload
		}).done(function (resp) {
			fiscalBusy = false;
			if (typeof onDone === 'function') {
				onDone(resp || { ok: false, error: 'Empty response' });
			}
		}).fail(function (xhr) {
			fiscalBusy = false;
			var msg = 'HTTP ' + xhr.status;
			if (xhr.responseJSON && xhr.responseJSON.error) {
				msg = xhr.responseJSON.error;
			}
			if (typeof onDone === 'function') {
				onDone({ ok: false, error: msg });
			}
		});
	}

	function refreshPosTicket(factureId) {
		if (typeof $ === 'undefined') {
			return;
		}
		if ($('#poslines').length && typeof w.place !== 'undefined') {
			var invId = parseInt(factureId || $('#invoiceid').val() || 0, 10);
			var url = 'invoice.php?place=' + encodeURIComponent(w.place) + '&token=' + encodeURIComponent(FISCALPRN_TOKEN);
			if (invId > 0) {
				url += '&invoiceid=' + encodeURIComponent(invId);
			}
			$('#poslines').load(url);
		} else if (typeof w.Refresh === 'function') {
			w.Refresh();
		}
	}

	w.FiscalPrnPrintInvoice = function (factureId, extraParams) {
		var id = parseInt(factureId || 0, 10);
		if (!id) {
			notifyMessage('Seleccione o abra un comprobante validado/pagado antes de imprimir fiscalmente.', true);
			return;
		}
		var payload = $.extend({
			action: 'print_invoice',
			facture_id: id
		}, extraParams || {});

		callFiscalEndpoint(payload, function (resp) {
			if (!resp.ok) {
				if (resp.error_code === 'ERR_AFFECTED_FISCAL_REQUIRED') {
					var num = w.prompt('Nota de Crédito: ingrese N° Factura Fiscal afectada (8 dígitos):', '');
					if (num === null) {
						return;
					}
					var fdate = w.prompt('Fecha Factura Fiscal afectada (DD/MM/YYYY o DD-MM-AAAA):', '');
					if (fdate === null) {
						return;
					}
					var serial = w.prompt('Serial Máquina Fiscal afectada (ej. Z7C...):', '');
					if (serial === null) {
						return;
					}
					w.FiscalPrnPrintInvoice(id, {
						affected_fiscal_number: $.trim(num),
						affected_fiscal_date: $.trim(fdate),
						affected_machine_serial: $.trim(serial)
					});
					return;
				}
				notifyMessage(resp.error || 'Fallo al emitir documento fiscal.', true);
				return;
			}
			notifyMessage('Documento Fiscal emitido #' + resp.fiscal_number + ' (Serial ' + (resp.machine_serial || '-') + ')', false);
			refreshPosTicket(id);
		});
	};

	w.FiscalPrnReprintInvoice = function (factureId) {
		var id = parseInt(factureId || 0, 10);
		if (!id) {
			return;
		}
		callFiscalEndpoint({
			action: 'reprint_copy',
			facture_id: id
		}, function (resp) {
			if (!resp.ok) {
				notifyMessage(resp.error || 'No se pudo reimprimir la copia fiscal.', true);
				return;
			}
			notifyMessage('Copia Fiscal #' + (resp.fiscal_number || '') + ' enviada a impresora.', false);
		});
	};

	w.FiscalPrnPrintCurrent = function () {
		var id = parseInt(($('#invoiceid').length ? $('#invoiceid').val() : 0) || w.invoiceid || 0, 10);
		if (!id) {
			notifyMessage('No hay una factura seleccionada en el ticket actual.', true);
			return;
		}
		w.FiscalPrnPrintInvoice(id);
	};

	w.FiscalPrnOpenConsole = function () {
		var url = FISCALPRN_CONSOLE_URL + '?dol_hide_topmenu=1&dol_hide_leftmenu=1';
		if (typeof $.colorbox === 'function') {
			$.colorbox({
				href: url,
				iframe: true,
				width: '92%',
				height: '90%'
			});
			return;
		}
		w.open(url, 'FiscalPrnConsole', 'width=1024,height=740,scrollbars=yes,resizable=yes');
	};
})(window, window.jQuery);
