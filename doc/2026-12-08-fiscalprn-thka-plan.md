# FiscalPrn THKA Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Implementar en el módulo `custom/fiscalprn` la impresión de facturas, notas de crédito, copias de auditoría y reportes X/Z hacia impresoras fiscales The Factory HKA (Venezuela V8.5.0), con transporte dual Local (`COM` / `IntTFHKA.exe` / `tfinulx`) y Remoto (`TCP/IP`), conversión automática `USD → VEF/VES` integrada con `multimoneda` y `posplus` (incluyendo IGTF 3% y cierre `199`), y botón explícito **"Imprimir Fiscal"** en TakePOS y Backoffice.

**Architecture:** Módulo externo nativo de Dolibarr 24 desacoplado en tres capas: (1) Protocolo TFHKA V8.5.0 (`TfhkaModelProfile`, `TfhkaCommandBuilder`, `TfhkaStatusParser`), (2) Transporte intercambiable (`LocalCliTransport` con `flock`, `TcpSocketTransport` con `stream_socket_client`, `MockTransport` en memoria), y (3) Servicio transaccional + Hooks Dolibarr (`FiscalPrintService`, `ActionsFiscalprn` con `$priority = 60` compatible con `POSPlus`, endpoint AJAX CSRF-safe y consola de reportes X/Z).

**Tech Stack:** PHP 8.3 (compatible PHP >= 7.2), Dolibarr 24.0.2 (`DoliDB`, `CommonObject`, `CommonHookActions`, `FormSetup`), MySQL 8.4 (`llx_`), binarios TFHKA (`IntTFHKA.exe` / `tfinulx`) y sockets TCP (`TfhkaNet.dll`).

**Spec:** `d:/laragon/www/fiscal/custom/fiscalprn/doc/2026-12-08-fiscalprn-thka-design.md`

## Global Constraints

- **Regla crítica de `AGENTS.md`:** **NUNCA ejecutar `git commit` ni `git push`** salvo petición explícita del usuario. Omitir pasos de commit en cada tarea y reportar los archivos verificados.
- **Sin dependencias externas:** No instalar paquetes Composer ni librerías JS externas; usar un bootstrap ligero compatible con `PHPUnit\Framework\TestCase` ejecutable con `D:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe`.
- **Estándares Dolibarr (`AGENTS.md`):** Indentación con **tabuladores** (Tabs), uso exclusivo de `$db` (`$db->escape()`, casts `(int)`/`(float)`), tablas con prefijo `llx_` (`MAIN_DB_PREFIX`), validación con `GETPOST()`, tokens CSRF `newToken()`, cadenas UI con `$langs->trans()`, sin modificar archivos del core ni de `posplus`/`multimoneda`.
- **Coexistencia con `posplus` y `multimoneda`:** Soportar códigos de bolívar `['VEF', 'VES', 'VED']` (`VEF` es el activo en esta BD) y usar `$priority = 60` en `ActionsFiscalprn` para no colisionar con `ActionsPosplus::actionButtons()` (`$priority = 50`, `return 1`).

## Review Focus

1. **Descuadre de ±0,01 Bs. al convertir `USD × tasa BCV` frente al acumulador fiscal:** `FiscalPrintService::printInvoice` lee `S2['amount_payable_ves']` tras enviar los ítems y ajusta el pago en moneda nacional para cuadrar exactamente con la impresora (cubierto en Task 5: `testPrintInvoiceAdjustsOneCentRoundingFromS2`).
2. **Doble clic o intento de re-fiscalizar una factura ya impresa:** Bloqueo inmediato consultando `llx_fiscalprn_document` (`status = 'PRINTED'`) antes de abrir el puerto o socket (cubierto en Task 5: `testPrintInvoiceRejectsAlreadyPrintedDocument`).
3. **Pagos mixtos `Bs.` (`LIQBS` cuenta `VEF`) + `USD` (`LIQ` cuenta `USD`) con IGTF 3% (`Flag 50 = 01`):** Envío de pagos en `Bs.` al slot `01..19`, pagos en `USD` al slot `20..24` y emisión obligatoria de comando `199` al cierre (cubierto en Task 1: `testBuildPaymentLinesWithIgtfAppends199` y Task 5: `testMixedBolivarAndUsdPaymentsWithIgtfClose199`).
4. **Caracteres especiales (`"Head & Shoulders"`, acentos, saltos de línea) y límite de 37 caracteres en `SRP-350` (VFP HKA):** Sanitización CP850/ASCII y truncamiento según perfil de modelo + envío por archivo de lote sin interpolación en `cmd.exe` (cubierto en Task 1: `testSanitizeAndTruncateForSrp350AndHka80`).
5. **Pérdida de botones en TakePOS cuando `POSPLUS_CASHCOUNT = 1`:** `ActionsPosplus` retorna `1` (reemplazo) con prioridad `50`; `ActionsFiscalprn` define `$priority = 60` y retorna `0` para anexar sus botones después del reemplazo (cubierto en Task 6: `testActionButtonsCoexistsWithPosplusReplaceHook`).

---

### Task 1: Perfiles de Modelo y Constructor de Comandos TFHKA V8.5.0

**Files:**
- Create: `d:/laragon/www/fiscal/custom/fiscalprn/test/phpunit/bootstrap_standalone.php`
- Create: `d:/laragon/www/fiscal/custom/fiscalprn/class/protocol/tfhkamodelprofile.class.php`
- Create: `d:/laragon/www/fiscal/custom/fiscalprn/class/protocol/tfhkacommandbuilder.class.php`
- Test: `d:/laragon/www/fiscal/custom/fiscalprn/test/phpunit/TfhkaCommandBuilderTest.php`

**Interfaces:**
- Produces:
  - `TfhkaModelProfile::fromModel(string $modelCode): TfhkaModelProfile` (`SRP350`, `HKA80`, `PP9PLUS`, `DT230`, `SRP812`, `HKA112`)
  - `TfhkaCommandBuilder::__construct(TfhkaModelProfile $profile, string $flag21 = '00', bool $flag50Igtf = false)`
  - `TfhkaCommandBuilder::sanitizeText(string $text, int $maxLen): string`
  - `TfhkaCommandBuilder::formatPrice(float $amountVes): string`
  - `TfhkaCommandBuilder::formatQuantity(float $qty): string`
  - `TfhkaCommandBuilder::buildCustomerHeader(string $rif, string $name, array $extraLines = array()): array`
  - `TfhkaCommandBuilder::buildCreditNoteHeader(string $affectedFiscalNum, string $affectedDate, string $affectedSerial, string $rif, string $name, array $extraLines = array()): array`
  - `TfhkaCommandBuilder::buildItemLines(string $docType, int $taxSlot, float $unitPriceVes, float $qty, string $description, float $discountPercent = 0.0, string $comment = ''): array`
  - `TfhkaCommandBuilder::buildPaymentAndCloseLines(array $payments): array`

- [ ] **Step 1: Crear bootstrap ligero de tests y test fallido `TfhkaCommandBuilderTest.php`**

Crear `bootstrap_standalone.php` con shim `PHPUnit\Framework\TestCase` (`assertSame`, `assertTrue`, `assertFalse`, `assertCount`, `assertStringContainsString`, `expectException`) cuando PHPUnit no está cargado, y escribir `TfhkaCommandBuilderTest.php` con:
- `testSanitizeAndTruncateForSrp350AndHka80()`: verifica que `"Champú Head & Shoulders Limpieza Renovadora 375 ml\n"` en `SRP350` se sanitiza a ASCII sin `\n` y longitud `<= 37`, y en `HKA80` conserva hasta `127` caracteres.
- `testBuildInvoiceItemsExemptAndGeneralWithDiscount()`:
  - Exento (`$taxSlot = 0`, Bs. `1077.50`, cant `2`): `" 000010775000002000Harina PAN 1 kg"`
  - Gravado 16% (`$taxSlot = 1`, Bs. `2810.88`, cant `1.5`, desc `10%`): `["!000028108800001500Mayonesa Mavesa", "p-1000"]`
- `testBuildCreditNoteRequiresFiveMandatoryHeadersAndPlacesCommentAfterItem()`: verifica orden `iF*`, `iD*`, `iI*`, `iR*`, `iS*`, luego `d1...` y luego `@Comentario`, y lanza `InvalidArgumentException` si falta `affectedSerial`.
- `testBuildPaymentLinesWithIgtfAppends199()`: con `$flag50Igtf = true`, pago parcial Bs. (`slot 1`, `2000.00`) + pago Divisa (`slot 20`, `1000.00`) produce `["201000000002000", "220000000001000", "199"]`.

- [ ] **Step 2: Ejecutar test para verificar que falla**

Run: `D:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe d:\laragon\www\fiscal\custom\fiscalprn\test\phpunit\TfhkaCommandBuilderTest.php`
Expected: FAIL (clases `TfhkaModelProfile` / `TfhkaCommandBuilder` no existen).

- [ ] **Step 3: Implementar `TfhkaModelProfile` y `TfhkaCommandBuilder`**

Implementar tablas de límites según Manual V8.5.0 Tablas 22, 27, 28, 30, 32 y 72 (`Flag 21 = 00` → precio `10` dígitos `8+2`, cantidad `8` dígitos `5+3`, pago parcial `2XX` + `12` dígitos `10+2`; `Flag 21 = 30` → precio `16` dígitos `14+2`, cantidad `17` dígitos `14+3`, rechazado si `!$profile->supportsFlag21Extended`).

- [ ] **Step 4: Ejecutar test para verificar que pasa**

Run: `D:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe d:\laragon\www\fiscal\custom\fiscalprn\test\phpunit\TfhkaCommandBuilderTest.php`
Expected: PASS (`0 failures`).

---

### Task 2: Decodificador Unificado de Estatus y Reportes (`TfhkaStatusParser`)

**Files:**
- Create: `d:/laragon/www/fiscal/custom/fiscalprn/class/protocol/tfhkastatusparser.class.php`
- Test: `d:/laragon/www/fiscal/custom/fiscalprn/test/phpunit/TfhkaStatusParserTest.php`

**Interfaces:**
- Produces:
  - `TfhkaStatusParser::parseFpStatus(string $raw): array`
  - `TfhkaStatusParser::parseS1(array|string $raw): array`
  - `TfhkaStatusParser::parseS2(array|string $raw): array`
  - `TfhkaStatusParser::parseS3(array|string $raw): array`
  - `TfhkaStatusParser::parseS5(array|string $raw): array`
  - `TfhkaStatusParser::parseReportXZ(array|string $raw): array`

- [ ] **Step 1: Escribir test fallido `TfhkaStatusParserTest.php`**

Incluir aserciones con tramas reales de ambos formatos:
- `testParseFpStatusFormats()`: `"4 0"` (TCP), `"TRUE   4   0"` / `"Status: 4 Error: 0"` (CLI) → `status_code=4`, `error_code=0`, `is_ready=true`, `in_fiscal_tx=false`; `"5 1"` → `in_fiscal_tx=true`, `has_error=true` (*Fin en la entrega de papel*).
- `testParseS1FromTcpPipeAndCliFixedWidth()`: verifica extracción idéntica de `last_invoice = '00000015'`, `machine_serial = 'Z7C1234567'`, `rif = 'J312171197'`, `z_counter` tanto desde arreglo TCP (`16` campos de `Form1.cs:221-225`) como desde trama fija de `114` chars (Familia B, Tabla 45 p. 54-55) y `129` chars (Familia A, Tabla 45 p. 55-56).
- `testParseS2ExtractsAmountPayableInBolivares()`: tanto desde `explode('|', ...)` TCP como desde trama fija `82`/`102` chars (Tabla 46 p. 57, dividiendo entre `100` los centavos enteros en trama fija).

- [ ] **Step 2: Ejecutar test para verificar que falla**

Run: `D:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe d:\laragon\www\fiscal\custom\fiscalprn\test\phpunit\TfhkaStatusParserTest.php`
Expected: FAIL (`TfhkaStatusParser` no definida).

- [ ] **Step 3: Implementar `TfhkaStatusParser`**

Soportar ambos orígenes (TCP `TfhkaNet.dll` separado por `|` y CLI `IntTFHKA.exe`/`tfinulx` de longitud fija según Tablas 45–65 del Manual V8.5.0) junto con diccionarios completos de códigos de Status (`0..12`) y Error (`0..153`).

- [ ] **Step 4: Ejecutar test para verificar que pasa**

Run: `D:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe d:\laragon\www\fiscal\custom\fiscalprn\test\phpunit\TfhkaStatusParserTest.php`
Expected: PASS (`0 failures`).

---

### Task 3: Capa de Transporte Dual (`LocalCliTransport`, `TcpSocketTransport`, `MockTransport`)

**Files:**
- Create: `d:/laragon/www/fiscal/custom/fiscalprn/class/transport/fiscaltransport.interface.php`
- Create: `d:/laragon/www/fiscal/custom/fiscalprn/class/transport/mocktransport.class.php`
- Create: `d:/laragon/www/fiscal/custom/fiscalprn/class/transport/tcpsockettransport.class.php`
- Create: `d:/laragon/www/fiscal/custom/fiscalprn/class/transport/localclitransport.class.php`
- Copy binaries into module: `d:/laragon/www/fiscal/custom/fiscalprn/bin/win/IntTFHKA.exe` y `d:/laragon/www/fiscal/custom/fiscalprn/bin/linux64/tfinulx`
- Test: `d:/laragon/www/fiscal/custom/fiscalprn/test/phpunit/FiscalTransportsTest.php`

**Interfaces:**
- Consumes: `TfhkaStatusParser` (Task 2)
- Produces:
  - `FiscalTransportInterface` (`checkPrinter(): bool`, `readFpStatus(): array`, `sendCmd(string $cmd): bool`, `sendBatch(array $commands): array`, `uploadStatus(string $code): array`, `uploadReport(string $code): array`, `getLastError(): string`)
  - `MockTransport::__construct(array $options = array())`
  - `TcpSocketTransport::__construct(string $host, int $port, int $timeoutSec = 5, int $reportTimeoutSec = 30)`
  - `LocalCliTransport::__construct(string $serialPort, string $runtimeDir, ?string $binaryPath = null)`

- [ ] **Step 1: Escribir test fallido `FiscalTransportsTest.php`**

Incluir:
- `testMockTransportSimulatesInvoiceS2IgtfAndIncrementsS1()`: envía ítems Exento (`1000.00`) + Gravado 16% (`2000.00` → IVA `320.00`), verifica `uploadStatus('S2')['amount_payable_ves'] === 3320.00`, paga en divisa `220...` + `199`, verifica `S1['last_invoice'] === '00000001'`.
- `testTcpSocketTransportFramingAndAbortOnNak()`: levanta un socket loopback efímero (`stream_socket_server("tcp://127.0.0.1:0")`) o stream par en el test que responde `Resultado:True\0` en línea 1 y `Resultado:False\0` en línea 2, verificando que `sendBatch` detiene el envío inmediatamente en la línea 2 (`ok === false`, `processed === 1`).
- `testLocalCliTransportWritesIsolatedPortFileAndBatchFile()`: usa un script dummy `.bat`/PHP como `$binaryPath` en un directorio temporal para verificar que `LocalCliTransport` crea `Puerto.dat` con `COM99`, adquiere `flock()`, escribe el lote limpio sin `\r` extraños y parsea `Retorno.txt`.

- [ ] **Step 2: Ejecutar test para verificar que falla**

Run: `D:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe d:\laragon\www\fiscal\custom\fiscalprn\test\phpunit\FiscalTransportsTest.php`
Expected: FAIL (clases de transporte no definidas).

- [ ] **Step 3: Copiar binarios SDK e implementar `FiscalTransportInterface`, `MockTransport`, `TcpSocketTransport` y `LocalCliTransport`**

Copiar `IntTFHKA.exe` y `tfinulx` (64-bit) desde `custom/thka` a `custom/fiscalprn/bin/`. Implementar:
- `TcpSocketTransport`: paquetes `Comando:Contenido\0` sobre `stream_socket_client`, lectura iterativa hasta `\0` (soporta tramas `U0Z` > 1024 bytes) y sin ningún `echo`.
- `LocalCliTransport`: bloqueo exclusivo `runtimeDir/.lock` con `flock()`, copia/enlace del binario si `IntTFHKA.exe` exige correr en su propio `cwd`, escritura de `batch_cmd.txt` y lectura de `Retorno.txt` / `status_error.txt` / `StatusData.txt`.
- `MockTransport`: máquina de estados completa TFHKA en memoria (soporta `iR*`, `iS*`, `iF*`, `iD*`, `iI*`, ítems factura/NC, descuentos `p-`, pagos `1XX`/`2XX`, `199`, `7`, `I0X`, `I0Z`, `S1`, `S2`, `S3`, `S5`, `U0X`, `U0Z`).

- [ ] **Step 4: Ejecutar test para verificar que pasa**

Run: `D:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe d:\laragon\www\fiscal\custom\fiscalprn\test\phpunit\FiscalTransportsTest.php`
Expected: PASS (`0 failures`).

---

### Task 4: Esquema SQL, Activación del Módulo, CRUD de Terminales y Configuración

**Files:**
- Modify: `d:/laragon/www/fiscal/custom/fiscalprn/core/modules/modFiscalPrn.class.php`
- Create: `d:/laragon/www/fiscal/custom/fiscalprn/sql/llx_fiscalprn_terminal.sql`
- Create: `d:/laragon/www/fiscal/custom/fiscalprn/sql/llx_fiscalprn_terminal.key.sql`
- Create: `d:/laragon/www/fiscal/custom/fiscalprn/sql/llx_fiscalprn_document.sql`
- Create: `d:/laragon/www/fiscal/custom/fiscalprn/sql/llx_fiscalprn_document.key.sql`
- Create: `d:/laragon/www/fiscal/custom/fiscalprn/sql/llx_fiscalprn_zreport.sql`
- Create: `d:/laragon/www/fiscal/custom/fiscalprn/sql/llx_fiscalprn_zreport.key.sql`
- Create: `d:/laragon/www/fiscal/custom/fiscalprn/class/fiscalterminal.class.php`
- Modify: `d:/laragon/www/fiscal/custom/fiscalprn/lib/fiscalprn.lib.php`
- Modify: `d:/laragon/www/fiscal/custom/fiscalprn/admin/setup.php`
- Create: `d:/laragon/www/fiscal/custom/fiscalprn/admin/terminals.php`
- Create: `d:/laragon/www/fiscal/custom/fiscalprn/langs/es_ES/fiscalprn.lang`
- Modify: `d:/laragon/www/fiscal/custom/fiscalprn/langs/en_US/fiscalprn.lang`
- Test: `d:/laragon/www/fiscal/custom/fiscalprn/test/phpunit/FiscalTerminalTest.php`

**Interfaces:**
- Consumes: `FiscalTransportInterface`, `LocalCliTransport`, `TcpSocketTransport`, `MockTransport` (Task 3)
- Produces:
  - Tablas `llx_fiscalprn_terminal`, `llx_fiscalprn_document`, `llx_fiscalprn_zreport` y extrafields en `facture` (`fiscalprn_num`, `fiscalprn_serial`, `fiscalprn_z`, `fiscalprn_status`)
  - `FiscalTerminal::fetch(int $id, string $code = ''): int`
  - `FiscalTerminal::fetchForPosTerminal(string $posTerminal): int`
  - `FiscalTerminal::buildTransport(): FiscalTransportInterface`
  - `FiscalTerminal::resolvePaymentSlot(string $paiementCode, bool $isForeignCurrency): int`

- [ ] **Step 1: Escribir test fallido `FiscalTerminalTest.php`**

Bootstrapping `master.inc.php` de Dolibarr en modo CLI:
- `testModuleActivationCreatesTablesAndExtrafields()`: activa `modFiscalPrn` (`init()`), verifica que existen las 3 tablas `llx_fiscalprn_*` y los extrafields de `facture`.
- `testTerminalCrudAndPaymentSlotResolution()`: crea un `FiscalTerminal` para `pos_terminal = '1'`, verifica `fetchForPosTerminal('1') > 0`, `resolvePaymentSlot('LIQBS', false) === 1` (`Efectivo Bs.`), `resolvePaymentSlot('CB', false) === 13` (`Tarjeta Débito/POS`), `resolvePaymentSlot('VIR', false) === 14` (`Pago Móvil/Transferencia`), y con `flag50_igtf = 1`, `resolvePaymentSlot('LIQ', true) === 20` (`Divisa USD`).

- [ ] **Step 2: Ejecutar test para verificar que falla**

Run: `D:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe d:\laragon\www\fiscal\custom\fiscalprn\test\phpunit\FiscalTerminalTest.php`
Expected: FAIL (`FiscalTerminal` y tablas no existen).

- [ ] **Step 3: Implementar tablas SQL, `modFiscalPrn`, `FiscalTerminal`, traducciones `es_ES`/`en_US` y páginas `admin/setup.php` + `admin/terminals.php`**

En `modFiscalPrn.class.php`:
- Registrar hooks `array('invoicecard', 'takeposfrontend', 'takeposinvoice', 'main')` y `'js' => array()` (cargado solo donde aplica).
- Declarar permisos `fiscalprn->read`, `fiscalprn->print`, `fiscalprn->reports`, `fiscalprn->admin` y menú en Herramientas/Facturación (*Consola Fiscal HKA*).
- En `init()`: llamar `$this->_load_tables('/fiscalprn/sql/')`, crear extrafields de solo lectura en `facture` (`ExtraFields::addExtraField`) y sembrar una terminal por defecto `TERM-POS1` (`COM99` / `127.0.0.1:8090`, modelo `SRP350`) si la tabla está vacía.
- En `admin/setup.php` y `admin/terminals.php`: pestañas de configuración global (moneda bolívar `VEF`/`VES`, impresión de líneas informativas USD/BCV, códigos de pago) y CRUD completo de terminales Local `COM` / Remoto `TCP` / `Mock` con botón **"Probar Conexión (S1 / S3 / S5)"**.

- [ ] **Step 4: Ejecutar test para verificar que pasa**

Run: `D:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe d:\laragon\www\fiscal\custom\fiscalprn\test\phpunit\FiscalTerminalTest.php`
Expected: PASS (`0 failures`, módulo `MAIN_MODULE_FISCALPRN` activo con tablas creadas).

---

### Task 5: Servicio Transaccional de Impresión Fiscal (`FiscalDocument` & `FiscalPrintService`)

**Files:**
- Create: `d:/laragon/www/fiscal/custom/fiscalprn/class/fiscaldocument.class.php`
- Create: `d:/laragon/www/fiscal/custom/fiscalprn/class/fiscalprintservice.class.php`
- Test: `d:/laragon/www/fiscal/custom/fiscalprn/test/phpunit/FiscalPrintServiceTest.php`

**Interfaces:**
- Consumes: `TfhkaModelProfile`, `TfhkaCommandBuilder` (Task 1), `TfhkaStatusParser` (Task 2), `FiscalTransportInterface` (Task 3), `FiscalTerminal` (Task 4)
- Produces:
  - `FiscalDocument::fetchByInvoice(int $factureId, string $onlyStatus = 'PRINTED'): int`
  - `FiscalPrintService::resolveBolivarRate(Facture $invoice): array` (`array('code' => string, 'rate' => float)`)
  - `FiscalPrintService::printInvoice(Facture $invoice, FiscalTerminal $terminal, User $user, array $manualAffected = array()): array`
  - `FiscalPrintService::reprintCopy(Facture $invoice, FiscalTerminal $terminal, User $user): array`
  - `FiscalPrintService::printReportX(FiscalTerminal $terminal, User $user): array`
  - `FiscalPrintService::printReportZ(FiscalTerminal $terminal, User $user): array`
  - `FiscalPrintService::cancelOpenTransaction(FiscalTerminal $terminal, User $user): array`

- [ ] **Step 1: Escribir test fallido `FiscalPrintServiceTest.php` (en transacción con rollback sobre BD Dolibarr + `MockTransport`)**

Incluir 5 pruebas integrales:
- `testResolveBolivarRateUsesInvoiceRateOrBcvMulticurrency()`: verifica que toma `multicurrency_tx` si la factura ya está en `VEF`, o lee `936.9604` de `llx_multicurrency_rate` (`VEF`) si la factura está en `USD`.
- `testPrintInvoiceAdjustsOneCentRoundingFromS2()`: factura con productos Exentos (`0%`) y Gravados (`16%`) pagada en `VEF`; fuerza `1` céntimo de diferencia en `S2` y verifica que el pago enviado cuadra al céntimo, guarda `llx_fiscalprn_document` (`status = 'PRINTED'`, `fiscal_number = '00000001'`) y actualiza `array_options['options_fiscalprn_num']`.
- `testPrintInvoiceRejectsAlreadyPrintedDocument()`: segunda llamada a `printInvoice()` sobre la misma factura retorna `ok === false` con código `ERR_ALREADY_PRINTED` sin enviar comandos al transporte.
- `testMixedBolivarAndUsdPaymentsWithIgtfClose199()`: factura cobrada mitad en cuenta `VEF` (`LIQBS`) y mitad en cuenta `USD` (`LIQ`) con `flag50_igtf = 1` envía slot `01`, slot `20` y cierra con `199`, registrando `total_igtf_ves > 0`.
- `testCreditNoteLoadsAffectedFiscalMetadataFromSourceInvoice()`: crea Nota de Crédito (`Facture::TYPE_CREDIT_NOTE`, `fk_facture_source = $invoice->id`) y verifica que envía `iF*00000001`, `iD*...` e `iI*...` automáticamente, más `printReportZ()` archivando en `llx_fiscalprn_zreport`.

- [ ] **Step 2: Ejecutar test para verificar que falla**

Run: `D:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe d:\laragon\www\fiscal\custom\fiscalprn\test\phpunit\FiscalPrintServiceTest.php`
Expected: FAIL (`FiscalDocument` / `FiscalPrintService` no existen).

- [ ] **Step 3: Implementar `FiscalDocument` y `FiscalPrintService`**

Flujo exacto de `printInvoice()`:
1. Verificar que la factura esté validada/pagada (`status >= Facture::STATUS_VALIDATED`) y no tenga registro `PRINTED` en `llx_fiscalprn_document`.
2. Verificar `transport->checkPrinter()` y `readFpStatus()` (si `in_fiscal_tx` o `has_error`, abortar y registrar intento `ERROR` sin corromper estado).
3. Resolver tasa Bolívar (`VEF`/`VES`/`VED`), construir cabeceras (incluyendo `iF*`/`iD*`/`iI*` para Notas de Crédito desde `FiscalDocument` de `fk_facture_source` o `$manualAffected`) + líneas de ítems/descuentos, y enviar ese primer bloque con `sendBatch()`.
4. Consultar `uploadStatus('S2')` para obtener `amount_payable_ves` real de la impresora; construir líneas de pago desde `llx_paiement_facture` + `llx_bank_account` (si no hay pagos aún en una factura a crédito de Backoffice, cerrar con medio `Crédito/Contado` configurado), ajustando ±0,05 Bs. máximos de redondeo, y enviar pagos + `199` (si `flag50_igtf = 1`).
5. Hacer polling breve de `readFpStatus()` hasta `is_ready === true`, leer `uploadStatus('S1')`, guardar `FiscalDocument` (`PRINTED`) y actualizar extrafields de la factura.

- [ ] **Step 4: Ejecutar test para verificar que pasa**

Run: `D:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe d:\laragon\www\fiscal\custom\fiscalprn\test\phpunit\FiscalPrintServiceTest.php`
Expected: PASS (`0 failures`).

---

### Task 6: Botón Explícito "Imprimir Fiscal" en TakePOS y Backoffice + Consola X/Z

**Files:**
- Create: `d:/laragon/www/fiscal/custom/fiscalprn/ajax/fiscal_action.php`
- Create: `d:/laragon/www/fiscal/custom/fiscalprn/js/fiscalprn_pos.js.php`
- Create: `d:/laragon/www/fiscal/custom/fiscalprn/class/actions_fiscalprn.class.php`
- Modify: `d:/laragon/www/fiscal/custom/fiscalprn/fiscalprnindex.php`
- Test: `d:/laragon/www/fiscal/custom/fiscalprn/test/phpunit/FiscalHooksIntegrationTest.php`

**Interfaces:**
- Consumes: `FiscalTerminal` (Task 4), `FiscalDocument`, `FiscalPrintService` (Task 5)
- Produces:
  - `ActionsFiscalprn` (`$priority = 60`): `actionButtons()`, `completeTakePosInvoiceHeader()`, `addHtmlHeader()`, `addMoreActionsButtons()`, `doActions()`
  - Endpoint JSON `custom/fiscalprn/ajax/fiscal_action.php` (`action` in `'print_invoice'|'reprint_copy'|'status'|'report_x'|'report_z'|'open_drawer'|'cancel_tx'`)
  - Consola UI `custom/fiscalprn/fiscalprnindex.php` (Estado en vivo `S1/S2/S3/S5`, Reporte X, Reporte Z con historial, Gaveta, Últimos documentos fiscales)

- [ ] **Step 1: Escribir test fallido `FiscalHooksIntegrationTest.php`**

Incluir:
- `testActionButtonsCoexistsWithPosplusReplaceHook()`: ejecuta `$hookmanager->initHooks(array('takeposfrontend'))` y `$hookmanager->executeHooks('ActionButtons', array('menus' => $baseMenus))` con `POSPLUS_CASHCOUNT = 1`; verifica que el arreglo resultante conserva los botones de `POSPlus` **y** contiene además los botones `FiscalPrnPrintCurrent()` (*Imprimir Fiscal*) y `FiscalPrnOpenConsole()` (*Caja Fiscal X/Z*).
- `testTakePosInvoiceHeaderShowsExplicitPrintButtonThenReprintBadge()`: verifica que para una factura pagada sin registro fiscal, `completeTakePosInvoiceHeader` renderiza el botón explícito `Imprimir Fiscal`, y tras imprimirla con `FiscalPrintService`, renderiza `Copia Fiscal #00000001`.
- `testInvoiceCardHookRendersExplicitFiscalButtonOnValidatedInvoice()`: verifica `addMoreActionsButtons` en contexto `invoicecard`.

- [ ] **Step 2: Ejecutar test para verificar que falla**

Run: `D:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe d:\laragon\www\fiscal\custom\fiscalprn\test\phpunit\FiscalHooksIntegrationTest.php`
Expected: FAIL (`ActionsFiscalprn` no existe).

- [ ] **Step 3: Implementar `ajax/fiscal_action.php`, `js/fiscalprn_pos.js.php`, `ActionsFiscalprn` y `fiscalprnindex.php`**

Detalles clave:
- `ActionsFiscalprn`: `$public $priority = 60;` (crítico para correr después de `ActionsPosplus`).
  - En TakePOS: botón explícito **"Imprimir Fiscal"** tanto en la cabecera del ticket pagado (`completeTakePosInvoiceHeader`) como en la barra superior (`ActionButtons`), llamando vía AJAX con token CSRF a `ajax/fiscal_action.php`, mostrando notificación clara del número fiscal asignado (`Factura Fiscal #00000001`) y refrescando la vista del ticket sin recargar toda la pantalla POS.
  - En Ficha de Factura (`invoicecard`): botón **"Imprimir Fiscal"** (con selector de terminal si hay varias activas, y modal de `iF*`/`iD*`/`iI*` solo cuando sea una Nota de Crédito cuya factura origen no tenga registro fiscal previo) y botón **"Reimprimir Copia Fiscal"** cuando ya fue emitida.
- `fiscalprnindex.php`: panel administrativo y de cajero (también embebible en modal colorbox de TakePOS con `?dol_hide_topmenu=1&dol_hide_leftmenu=1`) para consultar estado `S1/S3/S5`, emitir **Reporte X**, ejecutar **Cierre Diario Reporte Z** (con confirmación), abrir gaveta y ver bitácora de documentos fiscales emitidos.

- [ ] **Step 4: Ejecutar test para verificar que pasa**

Run: `D:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe d:\laragon\www\fiscal\custom\fiscalprn\test\phpunit\FiscalHooksIntegrationTest.php`
Expected: PASS (`0 failures`).

---

### Task 7: Agente Puente TCP C# para Cajas Windows 10/11 (`AgenteFiscalHKA`)

**Files:**
- Create: `d:/laragon/www/fiscal/custom/fiscalprn/client-agent/src/AgenteFiscalHKA.cs`
- Create: `d:/laragon/www/fiscal/custom/fiscalprn/client-agent/src/app.manifest`
- Create: `d:/laragon/www/fiscal/custom/fiscalprn/client-agent/dist/AgenteFiscalHKA.exe.config`
- Create: `d:/laragon/www/fiscal/custom/fiscalprn/client-agent/dist/settings.ini`
- Create: `d:/laragon/www/fiscal/custom/fiscalprn/client-agent/dist/README-CAJA.txt`
- Copy DLL: `d:/laragon/www/fiscal/custom/fiscalprn/client-agent/dist/TfhkaNet.dll`
- Modify: `d:/laragon/www/fiscal/custom/fiscalprn/admin/terminals.php` (botón **"Descargar Agente Windows POS (.zip)"**)
- Test: `d:/laragon/www/fiscal/custom/fiscalprn/test/phpunit/ClientAgentPackageTest.php`

**Interfaces:**
- Consumes: `TfhkaNet.dll` (`custom/thka/.../Socket TCPIP/TfhkaNet.dll`), protocolo TCP `Comando:Contenido\0` consumido por `TcpSocketTransport` (Task 3)
- Produces:
  - Binario compilado `custom/fiscalprn/client-agent/dist/AgenteFiscalHKA.exe` (`.NET 4.x`, `asInvoker`, sin UAC, `useLegacyV2RuntimeActivationPolicy="true"`)
  - Descarga empaquetada `.zip` desde `admin/terminals.php?action=download_agent&id=<term_id>` con `settings.ini` preconfigurado

- [ ] **Step 1: Escribir test fallido `ClientAgentPackageTest.php`**

Incluir:
- `testCompiledAgentArtifactsAndConfigExist()`: verifica existencia de `AgenteFiscalHKA.exe`, `TfhkaNet.dll`, `AgenteFiscalHKA.exe.config` (con `supportedRuntime version="v4.0"` y `useLegacyV2RuntimeActivationPolicy="true"`), manifiesto `asInvoker` (sin `requireAdministrator`) y generación del `.zip` con `settings.ini` preconfigurado para una terminal dada.
- `testAgentTcpServerMockModeRespondsToTcpSocketTransport()`: lanza `AgenteFiscalHKA.exe --headless --dry-run --host=127.0.0.1 --port=<ephemeral>` en proceso hijo, conecta con `TcpSocketTransport` desde PHP (`checkPrinter()`, `readFpStatus()`, `sendCmd('I0X')`), verifica respuestas `Resultado:...\0` y detiene el proceso limpiamente.

- [ ] **Step 2: Ejecutar test para verificar que falla**

Run: `D:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe d:\laragon\www\fiscal\custom\fiscalprn\test\phpunit\ClientAgentPackageTest.php`
Expected: FAIL (`AgenteFiscalHKA.exe` no existe aún).

- [ ] **Step 3: Implementar y compilar `AgenteFiscalHKA.cs` con `csc.exe` (.NET 4.0/4.8) + empaquetador `.zip` en `admin/terminals.php`**

Mejoras sobre `DemoTCPIP-PHP`:
- Escucha en `0.0.0.0` (LAN + VPN + `127.0.0.1`) o IP específica leída de `settings.ini` (`ComPort=AUTO`, `TcpBind=0.0.0.0`, `TcpPort=8090`, `AutoStart=1`).
- Exclusión mutua (`lock (_printerLock)`) en todas las llamadas a `TfhkaNet.IF.VE.Tfhka` para garantizar acceso serial en un solo hilo sincronizado (Manual V8.5.0 p. 85).
- Cero `MessageBox.Show()` bloqueantes: bitácora rotativa en `agente_fiscal.log` e icono en bandeja del sistema (*System Tray*) con estado de conexión y reconexión automática del puerto `COM`.
- Soporte de comandos `CheckFprinter()`, `ReadFpStatus()`, `SendCmd()`, `UploadStatus()` (`S1..S6`, `SV`), `UploadReport()` (`U0X`, `U0Z`) y bandera `--headless --dry-run` para diagnóstico de red sin impresora física.
- Compilar con `C:\Windows\Microsoft.NET\Framework64\v4.0.30319\csc.exe /target:winexe /win32manifest:app.manifest /reference:TfhkaNet.dll`.

- [ ] **Step 4: Ejecutar toda la suite de 7 tests del módulo `fiscalprn`**

Run: `D:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe d:\laragon\www\fiscal\custom\fiscalprn\test\phpunit\TfhkaCommandBuilderTest.php; D:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe d:\laragon\www\fiscal\custom\fiscalprn\test\phpunit\TfhkaStatusParserTest.php; D:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe d:\laragon\www\fiscal\custom\fiscalprn\test\phpunit\FiscalTransportsTest.php; D:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe d:\laragon\www\fiscal\custom\fiscalprn\test\phpunit\FiscalTerminalTest.php; D:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe d:\laragon\www\fiscal\custom\fiscalprn\test\phpunit\FiscalPrintServiceTest.php; D:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe d:\laragon\www\fiscal\custom\fiscalprn\test\phpunit\FiscalHooksIntegrationTest.php; D:\laragon\bin\php\php-8.3.33-Win32-vs16-x64\php.exe d:\laragon\www\fiscal\custom\fiscalprn\test\phpunit\ClientAgentPackageTest.php`
Expected: Todos los 7 archivos de prueba retornan `PASS (0 failures)` y código de salida `0`.
