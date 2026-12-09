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

CREATE TABLE llx_fiscalprn_terminal(
	rowid INTEGER AUTO_INCREMENT PRIMARY KEY,
	entity INTEGER DEFAULT 1 NOT NULL,
	code VARCHAR(32) NOT NULL,
	label VARCHAR(128) NOT NULL,
	pos_terminal VARCHAR(30) DEFAULT '' NOT NULL,
	transport_type VARCHAR(16) DEFAULT 'local_cli' NOT NULL,
	serial_port VARCHAR(32) DEFAULT 'COM1' NOT NULL,
	tcp_host VARCHAR(128) DEFAULT '127.0.0.1' NOT NULL,
	tcp_port INTEGER DEFAULT 8090 NOT NULL,
	printer_model VARCHAR(32) DEFAULT 'HKA80' NOT NULL,
	flag21 VARCHAR(4) DEFAULT '00' NOT NULL,
	flag50_igtf SMALLINT DEFAULT 1 NOT NULL,
	expected_serial VARCHAR(32) DEFAULT '',
	payment_map_json TEXT,
	status SMALLINT DEFAULT 1 NOT NULL,
	fk_user_creat INTEGER,
	date_creation DATETIME NOT NULL,
	tms TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=innodb;
