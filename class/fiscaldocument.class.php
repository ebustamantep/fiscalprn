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
 * \file       fiscalprn/class/fiscaldocument.class.php
 * \ingroup    fiscalprn
 * \brief      Persistence entity for printed TFHKA fiscal documents (audit log and double-print lock).
 */

require_once DOL_DOCUMENT_ROOT.'/core/class/commonobject.class.php';

/**
 * Fiscal document audit log record (llx_fiscalprn_document).
 */
class FiscalDocument extends CommonObject
{
	const STATUS_PRINTED = 'PRINTED';
	const STATUS_ERROR = 'ERROR';
	const STATUS_CANCELED = 'CANCELED';

	/** @var string */
	public $element = 'fiscaldocument';

	/** @var string */
	public $table_element = 'fiscalprn_document';

	/** @var int */
	public $fk_facture = 0;

	/** @var int */
	public $fk_terminal = 0;

	/** @var string */
	public $doc_type = 'INVOICE';

	/** @var string */
	public $fiscal_number = '';

	/** @var string */
	public $machine_serial = '';

	/** @var string */
	public $printer_rif = '';

	/** @var int */
	public $z_number = 0;

	/** @var string */
	public $currency_code_ves = 'VEF';

	/** @var float */
	public $currency_rate_ves = 1.0;

	/** @var float */
	public $total_base_ves = 0.0;

	/** @var float */
	public $total_tax_ves = 0.0;

	/** @var float */
	public $total_igtf_ves = 0.0;

	/** @var float */
	public $total_paid_ves = 0.0;

	/** @var string */
	public $affected_fiscal_number = '';

	/** @var string */
	public $affected_fiscal_date = '';

	/** @var string */
	public $affected_machine_serial = '';

	/** @var string */
	public $raw_commands = '';

	/** @var string */
	public $response_log = '';

	/** @var string */
	public $status = self::STATUS_PRINTED;

	/** @var int */
	public $fk_user_author = 0;

	/** @var int|string */
	public $date_printed = '';

	/**
	 * Constructor.
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Insert fiscal document log record.
	 *
	 * @param User $user      Author
	 * @param int  $notrigger Disable triggers
	 * @return int >0 if OK, <0 if KO
	 */
	public function create(User $user, int $notrigger = 0): int
	{
		global $conf;

		if (empty($this->date_printed)) {
			$this->date_printed = dol_now();
		}

		$sql = "INSERT INTO ".$this->db->prefix()."fiscalprn_document (";
		$sql .= "entity, fk_facture, fk_terminal, doc_type, fiscal_number, machine_serial, printer_rif, z_number,";
		$sql .= " currency_code_ves, currency_rate_ves, total_base_ves, total_tax_ves, total_igtf_ves, total_paid_ves,";
		$sql .= " affected_fiscal_number, affected_fiscal_date, affected_machine_serial, raw_commands, response_log, status, fk_user_author, date_printed";
		$sql .= ") VALUES (";
		$sql .= ((int) $conf->entity).",";
		$sql .= " ".((int) $this->fk_facture).",";
		$sql .= " ".((int) $this->fk_terminal).",";
		$sql .= " '".$this->db->escape($this->doc_type)."',";
		$sql .= " '".$this->db->escape($this->fiscal_number)."',";
		$sql .= " '".$this->db->escape($this->machine_serial)."',";
		$sql .= " '".$this->db->escape($this->printer_rif)."',";
		$sql .= " ".((int) $this->z_number).",";
		$sql .= " '".$this->db->escape($this->currency_code_ves)."',";
		$sql .= " ".((float) $this->currency_rate_ves).",";
		$sql .= " ".((float) $this->total_base_ves).",";
		$sql .= " ".((float) $this->total_tax_ves).",";
		$sql .= " ".((float) $this->total_igtf_ves).",";
		$sql .= " ".((float) $this->total_paid_ves).",";
		$sql .= " '".$this->db->escape($this->affected_fiscal_number)."',";
		$sql .= " '".$this->db->escape($this->affected_fiscal_date)."',";
		$sql .= " '".$this->db->escape($this->affected_machine_serial)."',";
		$sql .= " '".$this->db->escape($this->raw_commands)."',";
		$sql .= " '".$this->db->escape($this->response_log)."',";
		$sql .= " '".$this->db->escape($this->status)."',";
		$sql .= " ".((int) $user->id).",";
		$sql .= " '".$this->db->idate($this->date_printed)."'";
		$sql .= ")";

		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$this->id = (int) $this->db->last_insert_id($this->db->prefix()."fiscalprn_document");
		return $this->id;
	}

	/**
	 * Fetch fiscal document record for a Dolibarr invoice ID.
	 *
	 * @param int    $factureId  Dolibarr llx_facture rowid
	 * @param string $onlyStatus Status filter (empty = any, default PRINTED)
	 * @return int >0 if found, 0 if not found, <0 on error
	 */
	public function fetchByInvoice(int $factureId, string $onlyStatus = self::STATUS_PRINTED): int
	{
		$sql = "SELECT rowid, entity, fk_facture, fk_terminal, doc_type, fiscal_number, machine_serial, printer_rif, z_number,";
		$sql .= " currency_code_ves, currency_rate_ves, total_base_ves, total_tax_ves, total_igtf_ves, total_paid_ves,";
		$sql .= " affected_fiscal_number, affected_fiscal_date, affected_machine_serial, raw_commands, response_log, status, fk_user_author, date_printed";
		$sql .= " FROM ".$this->db->prefix()."fiscalprn_document";
		$sql .= " WHERE entity IN (".getEntity('fiscalprn').")";
		$sql .= " AND fk_facture = ".((int) $factureId);
		if ($onlyStatus !== '') {
			$sql .= " AND status = '".$this->db->escape($onlyStatus)."'";
		}
		$sql .= " ORDER BY rowid DESC LIMIT 1";

		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$obj = $this->db->fetch_object($resql);
		if (!$obj) {
			return 0;
		}
		$this->id = (int) $obj->rowid;
		$this->entity = (int) $obj->entity;
		$this->fk_facture = (int) $obj->fk_facture;
		$this->fk_terminal = (int) $obj->fk_terminal;
		$this->doc_type = (string) $obj->doc_type;
		$this->fiscal_number = (string) $obj->fiscal_number;
		$this->machine_serial = (string) $obj->machine_serial;
		$this->printer_rif = (string) $obj->printer_rif;
		$this->z_number = (int) $obj->z_number;
		$this->currency_code_ves = (string) $obj->currency_code_ves;
		$this->currency_rate_ves = (float) $obj->currency_rate_ves;
		$this->total_base_ves = (float) $obj->total_base_ves;
		$this->total_tax_ves = (float) $obj->total_tax_ves;
		$this->total_igtf_ves = (float) $obj->total_igtf_ves;
		$this->total_paid_ves = (float) $obj->total_paid_ves;
		$this->affected_fiscal_number = (string) $obj->affected_fiscal_number;
		$this->affected_fiscal_date = (string) $obj->affected_fiscal_date;
		$this->affected_machine_serial = (string) $obj->affected_machine_serial;
		$this->raw_commands = (string) ($obj->raw_commands ?? '');
		$this->response_log = (string) ($obj->response_log ?? '');
		$this->status = (string) $obj->status;
		$this->fk_user_author = (int) $obj->fk_user_author;
		$this->date_printed = $this->db->jdate($obj->date_printed);
		return 1;
	}
}
