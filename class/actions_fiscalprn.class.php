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
 * \file    custom/fiscalprn/class/actions_fiscalprn.class.php
 * \ingroup fiscalprn
 * \brief   Hook handler for TakePOS and Dolibarr Customer Invoices
 */

require_once __DIR__.'/fiscalterminal.class.php';
require_once __DIR__.'/fiscaldocument.class.php';
require_once __DIR__.'/fiscalprintservice.class.php';

class ActionsFiscalprn
{
	/** @var int Run after ActionsPosplus (priority 50) */
	public $priority = 60;

	/** @var DoliDB */
	public $db;

	/** @var string */
	public $error = '';

	/** @var string[] */
	public $errors = array();

	/** @var array */
	public $results = array();

	/** @var string */
	public $resprints = '';

	/**
	 * Constructor
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Inject JS helpers into TakePOS frontend page
	 *
	 * @param array       $parameters Hook metadata
	 * @param mixed       $object     Target object
	 * @param string      $action     Action code
	 * @param HookManager $hookmanager Hook manager
	 * @return int 0 on success
	 */
	public function addHtmlHeader($parameters, &$object, &$action, $hookmanager)
	{
		global $user;

		if (!isModEnabled('fiscalprn') || !$user->hasRight('fiscalprn', 'read')) {
			return 0;
		}
		$phpSelf = isset($_SERVER['PHP_SELF']) ? (string) $_SERVER['PHP_SELF'] : '';
		if (strpos($phpSelf, '/takepos/index.php') === false) {
			return 0;
		}

		$jsUrl = dol_buildpath('/custom/fiscalprn/js/fiscalprn_pos.js.php', 1);
		$this->resprints = '<script src="'.dol_escape_htmltag($jsUrl).'"></script>'."\n";
		return 0;
	}

	/**
	 * Append explicit fiscal printing and X/Z console buttons to TakePOS top bar.
	 * Returns 0 so ActionButtons preserves buttons set by earlier hooks (e.g. POSPlus priority 50).
	 *
	 * @param array       $parameters Hook parameters
	 * @param mixed       $object     Target object
	 * @param string      $action     Action code
	 * @param HookManager $hookmanager Hook manager
	 * @return int 0 to append
	 */
	public function actionButtons($parameters, &$object, &$action, $hookmanager)
	{
		global $langs, $user;

		if (!isModEnabled('fiscalprn') || !$user->hasRight('fiscalprn', 'read')) {
			return 0;
		}

		$langs->load('fiscalprn@fiscalprn');
		$buttons = array();

		if ($user->hasRight('fiscalprn', 'print')) {
			$buttons[] = array(
				'title' => '<span class="fa fa-receipt paddingrightonly"></span><div class="trunc">'.dol_escape_htmltag($langs->trans('FiscalPrnPrintButton')).'</div>',
				'action' => 'FiscalPrnPrintCurrent();',
			);
		}
		$buttons[] = array(
			'title' => '<span class="fa fa-print paddingrightonly"></span><div class="trunc">'.dol_escape_htmltag($langs->trans('FiscalPrnOpenConsole')).'</div>',
			'action' => 'FiscalPrnOpenConsole();',
		);

		$this->results = array($buttons);
		return 0;
	}

	/**
	 * Render explicit "Imprimir Fiscal" or "Copia Fiscal #..." button in TakePOS ticket header
	 *
	 * @param array       $parameters Hook parameters
	 * @param Facture     $object     TakePOS invoice object
	 * @param string      $action     Action code
	 * @param HookManager $hookmanager Hook manager
	 * @return int 0 on success
	 */
	public function completeTakePosInvoiceHeader($parameters, &$object, &$action, $hookmanager)
	{
		global $langs, $user;

		if (!isModEnabled('fiscalprn') || !$user->hasRight('fiscalprn', 'print')) {
			return 0;
		}
		if (!is_object($object) || empty($object->id)) {
			return 0;
		}
		// Only validated/closed non-abandoned fiscalizable documents (Standard or Credit Note)
		if ((int) $object->status === 0 || (int) $object->status === 3) {
			return 0;
		}

		$langs->load('fiscalprn@fiscalprn');
		$doc = new FiscalDocument($this->db);
		$found = $doc->fetchByInvoice((int) $object->id, FiscalDocument::STATUS_PRINTED);

		$html = '<div class="fiscalprn-takepos-bar" style="margin:4px 0;text-align:right;">';
		if ($found > 0 && $doc->fiscal_number !== '') {
			$label = $langs->trans('FiscalPrnReprintCopy', $doc->fiscal_number);
			$html .= '<button type="button" class="buttonfiscal" style="background:#1e7e34;color:#fff;border:0;border-radius:4px;padding:4px 10px;cursor:pointer;font-size:12px;" onclick="FiscalPrnReprintInvoice('.((int) $object->id).');">';
			$html .= '<span class="fa fa-print"></span> '.dol_escape_htmltag($label);
			$html .= '</button>';
		} else {
			$label = $langs->trans('FiscalPrnPrintButton');
			$html .= '<button type="button" class="buttonfiscal" style="background:#0d6efd;color:#fff;border:0;border-radius:4px;padding:4px 10px;cursor:pointer;font-size:12px;" onclick="FiscalPrnPrintInvoice('.((int) $object->id).');">';
			$html .= '<span class="fa fa-receipt"></span> '.dol_escape_htmltag($label);
			$html .= '</button>';
		}
		$html .= '</div>';

		$this->resprints = $html;
		return 0;
	}

	/**
	 * Handle explicit fiscal print/reprint actions triggered on Invoice Card (compta/facture/card.php)
	 *
	 * @param array       $parameters Hook parameters
	 * @param Facture     $object     Invoice object
	 * @param string      $action     Action code
	 * @param HookManager $hookmanager Hook manager
	 * @return int 0 on success
	 */
	public function doActions($parameters, &$object, &$action, $hookmanager)
	{
		global $conf, $langs, $user;

		$contexts = explode(':', (string) ($parameters['context'] ?? ''));
		if (!in_array('invoicecard', $contexts, true)) {
			return 0;
		}
		if (!isModEnabled('fiscalprn')) {
			return 0;
		}
		if ($action !== 'fiscalprn_print' && $action !== 'fiscalprn_reprint') {
			return 0;
		}
		if (!$user->hasRight('fiscalprn', 'print')) {
			setEventMessages($langs->trans('NotEnoughPermissions'), null, 'errors');
			$action = '';
			return 0;
		}
		if (!is_object($object) || empty($object->id) || $object->entity != $conf->entity) {
			return 0;
		}

		$langs->load('fiscalprn@fiscalprn');
		$terminalId = GETPOSTINT('terminal_id');
		$terminal = new FiscalTerminal($this->db);
		$foundTerm = $terminalId > 0
			? $terminal->fetch($terminalId)
			: $terminal->fetchForPosTerminal((string) $object->pos_source);

		if ($foundTerm <= 0 || (int) $terminal->status !== 1) {
			setEventMessages('No active fiscal terminal configured for this invoice/POS.', null, 'errors');
			$action = '';
			return 0;
		}

		$service = new FiscalPrintService($this->db);
		if ($action === 'fiscalprn_print') {
			$manualAffected = array(
				'fiscal_number' => trim(GETPOST('affected_fiscal_number', 'alphanohtml')),
				'fiscal_date' => trim(GETPOST('affected_fiscal_date', 'alphanohtml')),
				'machine_serial' => trim(GETPOST('affected_machine_serial', 'alphanohtml')),
			);
			$res = $service->printInvoice($object, $terminal, $user, $manualAffected);
			if (!empty($res['ok'])) {
				$msg = 'Documento Fiscal emitido #'.$res['fiscal_number'].' (Serial '.($res['machine_serial'] ?? '').')';
				setEventMessages($msg, null, 'mesgs');
				$object->fetch($object->id);
				$action = '';
			} else {
				if (($res['error_code'] ?? '') === 'ERR_AFFECTED_FISCAL_REQUIRED') {
					setEventMessages($res['error'], null, 'warnings');
					$action = 'fiscalprn_credit_prompt';
				} else {
					setEventMessages($res['error'] ?? 'Fiscal print failed', null, 'errors');
					$action = '';
				}
			}
		} elseif ($action === 'fiscalprn_reprint') {
			$res = $service->reprintCopy($object, $terminal, $user);
			if (!empty($res['ok'])) {
				setEventMessages('Copia Fiscal #'.($res['fiscal_number'] ?? '').' enviada a la impresora.', null, 'mesgs');
			} else {
				setEventMessages($res['error'] ?? 'Fiscal copy reprint failed', null, 'errors');
			}
			$action = '';
		}

		return 0;
	}

	/**
	 * Render explicit "Imprimir Fiscal" / "Copia Fiscal #..." action buttons on Dolibarr Invoice Card
	 *
	 * @param array       $parameters Hook parameters
	 * @param Facture     $object     Invoice object
	 * @param string      $action     Action code
	 * @param HookManager $hookmanager Hook manager
	 * @return int 0 on success
	 */
	public function addMoreActionsButtons($parameters, &$object, &$action, $hookmanager)
	{
		global $langs, $user;

		if (!isModEnabled('fiscalprn') || !$user->hasRight('fiscalprn', 'print')) {
			return 0;
		}
		if (!is_object($object) || empty($object->id)) {
			return 0;
		}
		if ((int) $object->status === 0 || (int) $object->status === 3) {
			return 0;
		}

		$langs->load('fiscalprn@fiscalprn');
		$doc = new FiscalDocument($this->db);
		$found = $doc->fetchByInvoice((int) $object->id, FiscalDocument::STATUS_PRINTED);

		$token = function_exists('newToken') ? newToken() : '';
		$selfUrl = $_SERVER['PHP_SELF'] ?? DOL_URL_ROOT.'/compta/facture/card.php';
		$html = '';

		if ($found > 0 && $doc->fiscal_number !== '') {
			$url = $selfUrl.'?id='.((int) $object->id).'&action=fiscalprn_reprint&token='.urlencode($token);
			$label = $langs->trans('FiscalPrnReprintCopy', $doc->fiscal_number);
			$html .= '<a class="butAction" href="'.dol_escape_htmltag($url).'">'.dol_escape_htmltag($label).'</a>';
		} else {
			$url = $selfUrl.'?id='.((int) $object->id).'&action=fiscalprn_print&token='.urlencode($token);
			$label = $langs->trans('FiscalPrnPrintButton');
			$html .= '<a class="butAction" href="'.dol_escape_htmltag($url).'">'.dol_escape_htmltag($label).'</a>';

			if ($action === 'fiscalprn_credit_prompt') {
				$html .= '<div class="fiscalprn-credit-prompt" style="margin-top:10px;padding:10px;border:1px solid #d0d7de;background:#f8f9fa;text-align:left;">';
				$html .= '<form method="post" action="'.dol_escape_htmltag($selfUrl.'?id='.((int) $object->id)).'">';
				$html .= '<input type="hidden" name="token" value="'.dol_escape_htmltag($token).'">';
				$html .= '<input type="hidden" name="action" value="fiscalprn_print">';
				$html .= '<strong>Datos de Factura Fiscal Afectada (Nota de Crédito SENIAT):</strong> ';
				$html .= ' N° Fiscal: <input type="text" name="affected_fiscal_number" size="10" required placeholder="00000123"> ';
				$html .= ' Fecha (DD/MM/YYYY): <input type="text" name="affected_fiscal_date" size="12" required placeholder="'.dol_print_date(dol_now(), '%d/%m/%Y').'"> ';
				$html .= ' Serial: <input type="text" name="affected_machine_serial" size="14" required placeholder="Z7C..."> ';
				$html .= '<button type="submit" class="button">Emitir Nota de Crédito Fiscal</button>';
				$html .= '</form></div>';
			}
		}

		$this->resprints = $html;
		return 0;
	}
}
