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
 * \file       fiscalprn/class/fiscalterminal.class.php
 * \ingroup    fiscalprn
 * \brief      Terminal configuration entity mapping POS terminals to local COM or remote TCP fiscal printers.
 */

require_once DOL_DOCUMENT_ROOT.'/core/class/commonobject.class.php';
require_once __DIR__.'/transport/fiscaltransport.interface.php';
require_once __DIR__.'/transport/localclitransport.class.php';
require_once __DIR__.'/transport/tcpsockettransport.class.php';
require_once __DIR__.'/transport/mocktransport.class.php';

/**
 * Fiscal printer terminal configuration object.
 */
class FiscalTerminal extends CommonObject
{
	const TRANSPORT_LOCAL = 'local_cli';
	const TRANSPORT_TCP = 'tcp_socket';
	const TRANSPORT_MOCK = 'mock';

	/** @var string */
	public $element = 'fiscalterminal';

	/** @var string */
	public $table_element = 'fiscalprn_terminal';

	/** @var int */
	public $ismultientitymanaged = 1;

	/** @var string */
	public $code = '';

	/** @var string */
	public $label = '';

	/** @var string */
	public $pos_terminal = '';

	/** @var string */
	public $transport_type = self::TRANSPORT_LOCAL;

	/** @var string */
	public $serial_port = 'COM1';

	/** @var string */
	public $tcp_host = '127.0.0.1';

	/** @var int */
	public $tcp_port = 8090;

	/** @var string */
	public $printer_model = 'HKA80';

	/** @var string */
	public $flag21 = '00';

	/** @var int */
	public $flag50_igtf = 1;

	/** @var string */
	public $expected_serial = '';

	/** @var string */
	public $payment_map_json = '';

	/** @var int */
	public $status = 1;

	/** @var int */
	public $fk_user_creat = 0;

	/** @var int|string */
	public $date_creation = '';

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
	 * Create terminal record.
	 *
	 * @param User $user      Author
	 * @param int  $notrigger Disable triggers
	 * @return int >0 if OK, <0 if KO
	 */
	public function create(User $user, int $notrigger = 0): int
	{
		global $conf;

		$this->code = trim($this->code);
		$this->label = trim($this->label);
		if ($this->code === '' || $this->label === '') {
			$this->error = 'ErrorFieldRequired';
			return -1;
		}
		if (empty($this->date_creation)) {
			$this->date_creation = dol_now();
		}

		$sql = "INSERT INTO ".$this->db->prefix()."fiscalprn_terminal (";
		$sql .= "entity, code, label, pos_terminal, transport_type, serial_port, tcp_host, tcp_port,";
		$sql .= " printer_model, flag21, flag50_igtf, expected_serial, payment_map_json, status, fk_user_creat, date_creation";
		$sql .= ") VALUES (";
		$sql .= ((int) $conf->entity).",";
		$sql .= " '".$this->db->escape($this->code)."',";
		$sql .= " '".$this->db->escape($this->label)."',";
		$sql .= " '".$this->db->escape(trim($this->pos_terminal))."',";
		$sql .= " '".$this->db->escape($this->transport_type)."',";
		$sql .= " '".$this->db->escape(trim($this->serial_port))."',";
		$sql .= " '".$this->db->escape(trim($this->tcp_host))."',";
		$sql .= " ".((int) $this->tcp_port).",";
		$sql .= " '".$this->db->escape(trim($this->printer_model))."',";
		$sql .= " '".$this->db->escape(trim($this->flag21))."',";
		$sql .= " ".((int) $this->flag50_igtf).",";
		$sql .= " '".$this->db->escape(trim($this->expected_serial))."',";
		$sql .= " ".($this->payment_map_json !== '' ? "'".$this->db->escape($this->payment_map_json)."'" : "NULL").",";
		$sql .= " ".((int) $this->status).",";
		$sql .= " ".((int) $user->id).",";
		$sql .= " '".$this->db->idate($this->date_creation)."'";
		$sql .= ")";

		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$this->id = (int) $this->db->last_insert_id($this->db->prefix()."fiscalprn_terminal");
		return $this->id;
	}

	/**
	 * Fetch terminal by ID or code.
	 *
	 * @param int    $id   Row ID
	 * @param string $code Unique terminal code
	 * @return int >0 if found, 0 if not found, <0 on error
	 */
	public function fetch(int $id, string $code = ''): int
	{
		$sql = "SELECT rowid, entity, code, label, pos_terminal, transport_type, serial_port, tcp_host, tcp_port,";
		$sql .= " printer_model, flag21, flag50_igtf, expected_serial, payment_map_json, status, fk_user_creat, date_creation";
		$sql .= " FROM ".$this->db->prefix()."fiscalprn_terminal";
		$sql .= " WHERE entity IN (".getEntity('fiscalprn').")";
		if ($id > 0) {
			$sql .= " AND rowid = ".((int) $id);
		} else {
			$sql .= " AND code = '".$this->db->escape(trim($code))."'";
		}

		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$obj = $this->db->fetch_object($resql);
		if (!$obj) {
			return 0;
		}
		$this->hydrateFromRow($obj);
		return 1;
	}

	/**
	 * Fetch active terminal linked to a TakePOS terminal number (falls back to default active terminal if single).
	 *
	 * @param string $posTerminal TakePOS terminal number (e.g. '1')
	 * @return int >0 if found, 0 if none, <0 on error
	 */
	public function fetchForPosTerminal(string $posTerminal = ''): int
	{
		$posTerminal = trim($posTerminal);
		$sql = "SELECT rowid, entity, code, label, pos_terminal, transport_type, serial_port, tcp_host, tcp_port,";
		$sql .= " printer_model, flag21, flag50_igtf, expected_serial, payment_map_json, status, fk_user_creat, date_creation";
		$sql .= " FROM ".$this->db->prefix()."fiscalprn_terminal";
		$sql .= " WHERE entity IN (".getEntity('fiscalprn').")";
		$sql .= " AND status = 1";
		if ($posTerminal !== '') {
			$sql .= " ORDER BY (CASE WHEN pos_terminal = '".$this->db->escape($posTerminal)."' THEN 0 WHEN pos_terminal = '' THEN 1 ELSE 2 END), rowid ASC";
		} else {
			$sql .= " ORDER BY (CASE WHEN pos_terminal = '' THEN 0 ELSE 1 END), rowid ASC";
		}
		$sql .= " LIMIT 1";

		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$obj = $this->db->fetch_object($resql);
		if (!$obj) {
			return 0;
		}
		$this->hydrateFromRow($obj);
		return 1;
	}

	/**
	 * Update existing terminal record.
	 *
	 * @param User $user      User
	 * @param int  $notrigger Disable triggers
	 * @return int >0 if OK, <0 if KO
	 */
	public function update(User $user, int $notrigger = 0): int
	{
		$sql = "UPDATE ".$this->db->prefix()."fiscalprn_terminal SET";
		$sql .= " code = '".$this->db->escape(trim($this->code))."'";
		$sql .= ", label = '".$this->db->escape(trim($this->label))."'";
		$sql .= ", pos_terminal = '".$this->db->escape(trim($this->pos_terminal))."'";
		$sql .= ", transport_type = '".$this->db->escape($this->transport_type)."'";
		$sql .= ", serial_port = '".$this->db->escape(trim($this->serial_port))."'";
		$sql .= ", tcp_host = '".$this->db->escape(trim($this->tcp_host))."'";
		$sql .= ", tcp_port = ".((int) $this->tcp_port);
		$sql .= ", printer_model = '".$this->db->escape(trim($this->printer_model))."'";
		$sql .= ", flag21 = '".$this->db->escape(trim($this->flag21))."'";
		$sql .= ", flag50_igtf = ".((int) $this->flag50_igtf);
		$sql .= ", expected_serial = '".$this->db->escape(trim($this->expected_serial))."'";
		$sql .= ", payment_map_json = ".($this->payment_map_json !== '' ? "'".$this->db->escape($this->payment_map_json)."'" : "NULL");
		$sql .= ", status = ".((int) $this->status);
		$sql .= " WHERE rowid = ".((int) $this->id);

		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		return 1;
	}

	/**
	 * Delete terminal record.
	 *
	 * @param User $user      User
	 * @param int  $notrigger Disable triggers
	 * @return int >0 if OK, <0 if KO
	 */
	public function delete(User $user, int $notrigger = 0): int
	{
		$sql = "DELETE FROM ".$this->db->prefix()."fiscalprn_terminal WHERE rowid = ".((int) $this->id);
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		return 1;
	}

	/**
	 * List all terminals for current entity.
	 *
	 * @param bool $onlyActive Filter active only
	 * @return FiscalTerminal[]
	 */
	public function fetchAll(bool $onlyActive = false): array
	{
		$out = array();
		$sql = "SELECT rowid, entity, code, label, pos_terminal, transport_type, serial_port, tcp_host, tcp_port,";
		$sql .= " printer_model, flag21, flag50_igtf, expected_serial, payment_map_json, status, fk_user_creat, date_creation";
		$sql .= " FROM ".$this->db->prefix()."fiscalprn_terminal";
		$sql .= " WHERE entity IN (".getEntity('fiscalprn').")";
		if ($onlyActive) {
			$sql .= " AND status = 1";
		}
		$sql .= " ORDER BY rowid ASC";

		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$t = new self($this->db);
				$t->hydrateFromRow($obj);
				$out[] = $t;
			}
		}
		return $out;
	}

	/**
	 * Build transport driver matching this terminal's configuration.
	 *
	 * @return FiscalTransportInterface
	 */
	public function buildTransport(): FiscalTransportInterface
	{
		if ($this->transport_type === self::TRANSPORT_TCP) {
			return new TcpSocketTransport($this->tcp_host, (int) $this->tcp_port, 5, 30);
		}
		if ($this->transport_type === self::TRANSPORT_MOCK) {
			return new MockTransport(array(
				'machine_serial' => ($this->expected_serial !== '' ? $this->expected_serial : 'Z7C9999988'),
				'flag50_igtf' => ((int) $this->flag50_igtf === 1),
			));
		}
		$runtimeBase = defined('DOL_DATA_ROOT') ? DOL_DATA_ROOT : sys_get_temp_dir();
		$runtimeDir = rtrim($runtimeBase, '/\\').'/fiscalprn/runtime/term_'.max(1, (int) $this->id);
		return new LocalCliTransport($this->serial_port, $runtimeDir);
	}

	/**
	 * Resolve Dolibarr c_paiement code + currency flag into TFHKA payment slot (01..24).
	 *
	 * @param string $paiementCode      Dolibarr payment code (e.g. LIQ, LIQBS, CB, VIR, CHQ)
	 * @param bool   $isForeignCurrency True when bank account is in foreign currency (e.g. USD)
	 * @return int TFHKA slot 1..24
	 */
	public function resolvePaymentSlot(string $paiementCode, bool $isForeignCurrency): int
	{
		$code = strtoupper(trim($paiementCode));
		$customMap = array();
		if ($this->payment_map_json !== '') {
			$decoded = json_decode($this->payment_map_json, true);
			if (is_array($decoded)) {
				$customMap = $decoded;
			}
		}

		$lookupKey = $code.($isForeignCurrency ? '_FX' : '_VES');
		if (isset($customMap[$lookupKey])) {
			return (int) $customMap[$lookupKey];
		}
		if (isset($customMap[$code])) {
			return (int) $customMap[$code];
		}

		// Foreign currency payments require slots 20..24 when IGTF Flag 50=01 is enabled
		if ($isForeignCurrency && (int) $this->flag50_igtf === 1) {
			if (strpos($code, 'LIQ') === 0) {
				return 20; // Divisa 1 (Efectivo USD)
			}
			if ($code === 'CB') {
				return 21; // Divisa 2 (Tarjeta Internacional / Zelle)
			}
			return 22; // Divisa 3 (Transferencia Divisa)
		}

		// National currency slots (01..19)
		if ($code === 'LIQBS' || strpos($code, 'LIQ') === 0) {
			return 1; // Efectivo Bs
		}
		if ($code === 'CHQ') {
			return 7; // Cheque
		}
		if ($code === 'CB') {
			return 13; // Tarjeta Debito/Credito POS
		}
		if ($code === 'VIR' || $code === 'PRE') {
			return 14; // Pago Movil / Transferencia
		}
		return 1;
	}

	/**
	 * Populate properties from DB row.
	 *
	 * @param object $obj DB row object
	 * @return void
	 */
	private function hydrateFromRow($obj): void
	{
		$this->id = (int) $obj->rowid;
		$this->entity = (int) $obj->entity;
		$this->code = (string) $obj->code;
		$this->label = (string) $obj->label;
		$this->pos_terminal = (string) $obj->pos_terminal;
		$this->transport_type = (string) $obj->transport_type;
		$this->serial_port = (string) $obj->serial_port;
		$this->tcp_host = (string) $obj->tcp_host;
		$this->tcp_port = (int) $obj->tcp_port;
		$this->printer_model = (string) $obj->printer_model;
		$this->flag21 = (string) $obj->flag21;
		$this->flag50_igtf = (int) $obj->flag50_igtf;
		$this->expected_serial = (string) $obj->expected_serial;
		$this->payment_map_json = (string) ($obj->payment_map_json ?? '');
		$this->status = (int) $obj->status;
		$this->fk_user_creat = (int) $obj->fk_user_creat;
		$this->date_creation = $this->db->jdate($obj->date_creation);
	}
}
