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

CREATE TABLE llx_fiscalprn_zreport(
	rowid INTEGER AUTO_INCREMENT PRIMARY KEY,
	entity INTEGER DEFAULT 1 NOT NULL,
	fk_terminal INTEGER NOT NULL,
	z_number INTEGER DEFAULT 0 NOT NULL,
	machine_serial VARCHAR(32) DEFAULT '',
	printer_rif VARCHAR(32) DEFAULT '',
	last_invoice VARCHAR(32) DEFAULT '',
	last_credit_note VARCHAR(32) DEFAULT '',
	exempt_sales_ves DOUBLE(24,8) DEFAULT 0 NOT NULL,
	general_base_ves DOUBLE(24,8) DEFAULT 0 NOT NULL,
	general_tax_ves DOUBLE(24,8) DEFAULT 0 NOT NULL,
	reduced_base_ves DOUBLE(24,8) DEFAULT 0 NOT NULL,
	reduced_tax_ves DOUBLE(24,8) DEFAULT 0 NOT NULL,
	igtf_base_ves DOUBLE(24,8) DEFAULT 0 NOT NULL,
	igtf_tax_ves DOUBLE(24,8) DEFAULT 0 NOT NULL,
	nc_total_ves DOUBLE(24,8) DEFAULT 0 NOT NULL,
	raw_payload TEXT,
	fk_user_author INTEGER,
	date_closed DATETIME NOT NULL,
	tms TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
