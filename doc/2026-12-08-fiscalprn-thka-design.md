# Diseño Aprobado: Impresión Fiscal TFHKA Venezuela en Dolibarr (`fiscalprn`)

**Fecha:** 2026-12-08
**Módulo destino:** `d:/laragon/www/fiscal/custom/fiscalprn`
**Ecosistema existente detectado:** Dolibarr 24.0.2 (`USD` moneda principal), `multimoneda` (sincronización automática BCV sobre código `VEF`/`VES`/`VED`), `posplus` (cobros multimoneda en TakePOS con turnos de caja y cuentas en `USD`/`VEF`), `variousplus` y activos oficiales The Factory HKA en `custom/thka`.

---

## 1. Decisiones de Diseño Confirmadas

1. **Transporte Dual (Local + Remoto) desde Fase 1:**
   - **`LocalCliTransport`**: Ejecuta `IntTFHKA.exe` (Windows) o `tfinulx` (Linux 64-bit) en un directorio de ejecución aislado por terminal (`DOL_DATA_ROOT/fiscalprn/runtime/term_<id>/`), protegido con `flock()` y envío por archivo de lote (`SendFileCmd`) para evitar inyección de comandos y colisiones de `Puerto.dat` / `Retorno.txt`.
   - **`TcpSocketTransport`**: Cliente TCP puro con `stream_socket_client()` (sin depender de `ext-sockets`), protocolo `Comando:Contenido\0` compatible con el puente C# `TfhkaNet.dll` (`DemoTCPIP-PHP` y el nuevo `AgenteFiscalHKA`), timeouts explícitos (`5s` comandos regulares, `30s` Reporte Z) y aborto inmediato ante `NAK`/`False`.
   - **`AgenteFiscalHKA` (`custom/fiscalprn/client-agent/`)**: Puente TCP C# propio mejorado y compilado con `csc.exe` para **.NET Framework 4.x / 4.8** (preinstalado en Windows 10/11) con `useLegacyV2RuntimeActivationPolicy="true"` para cargar `TfhkaNet.dll` sin requerir `.NET 3.5`, manifiesto `asInvoker` (sin prompt UAC de Administrador), soporte de escucha en `0.0.0.0` / `127.0.0.1` / IP LAN-VPN, `lock` de sincronización sobre el puerto serial (un solo hilo hacia la impresora según Manual V8.5.0 p. 85), auto-inicio desatendido vía `settings.ini` sin `MessageBox` bloqueantes, icono en bandeja del sistema (*System Tray*) y descarga en `.zip` desde la administración de terminales de Dolibarr.
   - **`MockTransport`**: Emulador determinista en memoria para pruebas automatizadas PHPUnit sin hardware.

2. **Integración Nativa con `multimoneda` (`USD → VEF/VES`) y `posplus` (IGTF 3%):**
   - La impresora fiscal SENIAT registra montos exclusivamente en **Bolívares (`Bs.`)**.
   - Si la factura ya tiene moneda extranjera bolívar (`multicurrency_code` en `['VEF', 'VES', 'VED']` con `multicurrency_tx > 0`, como las generadas por `posplus`), se utiliza exactamente `multicurrency_tx` de la factura. Si la factura está en `USD`, se consulta la tasa BCV vigente en `llx_multicurrency_rate` (`MultiCurrency::getIdAndTxFromCode`) para la moneda bolívar configurada (`VEF` por defecto en esta instalación).
   - Los pagos registrados en `llx_paiement_facture` se clasifican según la moneda de la cuenta bancaria/caja (`llx_bank_account.currency_code`):
     - Cuenta en **Bolívares (`VEF`/`VES`/`VED`)** → Medios TFHKA `01..19` (Moneda Nacional, sin IGTF).
     - Cuenta en **Divisa (`USD`)** → Medios TFHKA `20..24` (Moneda Extranjera; cuando la terminal tiene `Flag 50 = 01`, la impresora calcula e imprime el 3% de IGTF y el documento cierra obligatoriamente con comando `199`).
   - Antes de enviar pagos, se consulta **`Status S2`** (`amount_payable_ves`) para absorber diferencias de ±0,01 Bs. por redondeo entre Dolibarr y la máquina fiscal.

3. **Disparo mediante Botón Explícito de Impresión Fiscal:**
   - **No** se imprime automáticamente al validar el pago.
   - En **TakePOS**:
     - Botón explícito **"Imprimir Fiscal"** en la cabecera del ticket cerrado/pagado (`completeTakePosInvoiceHeader`) y en la barra superior de acciones (`ActionButtons`, con `$priority = 60` en `ActionsFiscalprn` para ejecutarse después de `ActionsPosplus` que usa `$priority = 50` y `return 1`).
     - Una vez impreso, el botón cambia a **"Copia Fiscal #XXXXXXXX"** (reimpresión desde memoria de auditoría `RF`/`RC`), bloqueando doble fiscalización.
   - En **Backoffice (Ficha de Factura y Nota de Crédito `invoicecard`)**:
     - Botón **"Imprimir Fiscal"** en facturas y notas de crédito validadas/pagadas (`Facture::TYPE_STANDARD` y `Facture::TYPE_CREDIT_NOTE`).
     - Para Notas de Crédito, obtiene automáticamente `iF*` (número fiscal origen), `iD*` (fecha fiscal origen) e `iI*` (serial máquina fiscal) desde `llx_fiscalprn_document` de `fk_facture_source` (o permite ingreso manual si la factura afectada es previa al módulo).

---

## 2. Restricciones Globales (`AGENTS.md`)

- Compatible con PHP >= 7.2 y probado en PHP 8.3.33 de Laragon; indentación con **tabuladores** (PSR-12 adaptado a Dolibarr).
- Uso exclusivo de `$db` de Dolibarr (prohibido PDO/MySQLi directo), prefijo `llx_` (`MAIN_DB_PREFIX`), tokens CSRF (`newToken()`), validación con `GETPOST()`, permisos `$user->hasRight('fiscalprn', ...)` y filtro `entity`.
- **Prohibido ejecutar `git commit` o `git push`** salvo instrucción explícita del usuario (`AGENTS.md` regla crítica).
- Cero modificaciones a archivos del core de Dolibarr ni a `posplus`/`multimoneda`.

---

## 3. Modelo de Datos (`custom/fiscalprn/sql/`)

1. **`llx_fiscalprn_terminal`**:
   - `rowid`, `entity`, `code`, `label`, `pos_terminal` (ej. `'1'`), `transport_type` (`'local_cli'`, `'tcp_socket'`, `'mock'`), `serial_port` (`'COM99'`, `'COM3'`, `'/dev/ttyUSB0'`), `tcp_host` (`'127.0.0.1'`), `tcp_port` (`8090`), `printer_model` (`'SRP350'`, `'HKA80'`, `'PP9PLUS'`, `'DT230'`, `'SRP812'`, `'HKA112'`), `flag21` (`'00'`), `flag50_igtf` (`0` o `1`), `expected_serial`, `payment_map_json`, `status` (`1` activo, `0` inactivo), `date_creation`, `tms`.
2. **`llx_fiscalprn_document`**:
   - `rowid`, `entity`, `fk_facture`, `fk_terminal`, `doc_type` (`'INVOICE'`, `'CREDIT_NOTE'`, `'DEBIT_NOTE'`), `fiscal_number`, `machine_serial`, `printer_rif`, `z_number`, `currency_code_ves`, `currency_rate_ves`, `total_base_ves`, `total_tax_ves`, `total_igtf_ves`, `total_paid_ves`, `affected_fiscal_number`, `affected_fiscal_date`, `affected_machine_serial`, `raw_commands`, `response_log`, `status` (`'PRINTED'`, `'ERROR'`, `'CANCELED'`), `fk_user_author`, `date_printed`, `tms`.
   - Índice único lógico de control en servicio: una factura (`fk_facture`) no puede tener más de un registro con `status = 'PRINTED'`.
3. **`llx_fiscalprn_zreport`**:
   - `rowid`, `entity`, `fk_terminal`, `z_number`, `machine_serial`, `printer_rif`, `last_invoice`, `last_credit_note`, `exempt_sales_ves`, `general_base_ves`, `general_tax_ves`, `reduced_base_ves`, `reduced_tax_ves`, `igtf_base_ves`, `igtf_tax_ves`, `nc_total_ves`, `raw_payload`, `fk_user_author`, `date_closed`, `tms`.
