-- Copyright (C) 2026		Edgar Bustamante	<ebustamantep@gmail.com>
--
-- This program is free software: you can redistribute it and/or modify
-- it under the terms of the GNU General Public License as published by
-- the Free Software Foundation; either version 3 of the License, or
-- (at your option) any later version.
--
-- This program is distributed in the hope that it will be useful,
-- but WITHOUT ANY WARRANTY; without even the implied warranty of
-- MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
-- GNU General Public License for more details.
--
-- You should have received a copy of the GNU General Public License
-- along with this program.  If not, see https://www.gnu.org/licenses/.

CREATE TABLE llx_fiscalprn_document(
	rowid INTEGER AUTO_INCREMENT PRIMARY KEY,
	entity INTEGER DEFAULT 1 NOT NULL,
	fk_facture INTEGER NOT NULL,
	fk_terminal INTEGER NOT NULL,
	doc_type VARCHAR(16) NOT NULL,
	fiscal_number VARCHAR(32) DEFAULT '',
	machine_serial VARCHAR(32) DEFAULT '',
	printer_rif VARCHAR(32) DEFAULT '',
	z_number INTEGER DEFAULT 0 NOT NULL,
	currency_code_ves VARCHAR(8) DEFAULT 'VEF' NOT NULL,
	currency_rate_ves DOUBLE(24,8) DEFAULT 1 NOT NULL,
	total_base_ves DOUBLE(24,8) DEFAULT 0 NOT NULL,
	total_tax_ves DOUBLE(24,8) DEFAULT 0 NOT NULL,
	total_igtf_ves DOUBLE(24,8) DEFAULT 0 NOT NULL,
	total_paid_ves DOUBLE(24,8) DEFAULT 0 NOT NULL,
	affected_fiscal_number VARCHAR(32) DEFAULT '',
	affected_fiscal_date VARCHAR(16) DEFAULT '',
	affected_machine_serial VARCHAR(32) DEFAULT '',
	raw_commands MEDIUMTEXT,
	response_log TEXT,
	status VARCHAR(16) DEFAULT 'PRINTED' NOT NULL,
	fk_user_author INTEGER,
	date_printed DATETIME NOT NULL,
	tms TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
