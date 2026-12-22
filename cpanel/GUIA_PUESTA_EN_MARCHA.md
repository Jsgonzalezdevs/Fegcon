# Puesta en marcha de Gestión FEGCON

## Reglas vigentes

Estas reglas quedan definidas por FEGCON en el sistema; el Operador solo las consulta. Las escrituras de operación hechas por el Operador quedan pendientes hasta que la Superadmin las apruebe.

- El ahorro total se distribuye en 30% a la vista, con disponibilidad inmediata, y 70% en aportes que sirven de base para el cupo de crédito.
- Solo existe la línea de libre inversión. Su tasa fija es 2% mensual sobre saldo pendiente y su plazo va de 1 a 60 meses.
- Para libranza se requieren los dos últimos desprendibles y certificación laboral. Para independientes se requiere declaración de renta y uno o dos codeudores según el monto evaluado por la Superadmin.
- El cupo equivale a 3, 4 o 5 veces el 70% de los aportes, según decisión de la Superadmin para cada solicitud.
- La mora se calcula como capital de la cuota × (tasa de usura vigente del período ÷ 100) ÷ 360 × días en mora. La Superadmin registra el porcentaje aplicable a cada mes.
- Los cobros individuales se realizan quincenal o mensualmente por WhatsApp. A las empresas se les remiten cobros por libranza los días 10 y 20, con aportes, cuotas de crédito y convenios cuando aplique.
- FEGCON conserva diez formatos firmados por cada pagaré, todos obligatorios. La lista está en `lib/promissory-documents.ts`.
- Se conserva el original físico firmado y se sube el escaneo. Solo la Superadmin descarga el seguro de vida y el expediente completo, porque traen datos de salud.
- La garantía FRG y Datacrédito se registran por crédito y se restan del desembolso; no cambian la deuda ni las cuotas. FEGCON no ha definido una tarifa, así que el valor se ingresa a mano.
- El plan de cuotas es mensual, como dice el pagaré. Si el descuento es quincenal, la cuota se reparte en dos descuentos iguales.
- De cada codeudor (máximo dos) se registran nombre, cédula, teléfono y dirección; empresa y correo son opcionales.

## Usuarios y autorización

- `superadmin`: cuenta única creada en la instalación inicial. Administra la configuración y aprueba o rechaza cambios.
- `operador`: puede consultar y solicitar operaciones; sus altas y decisiones quedan en una bandeja de aprobación.
- La API exige la autorización en el servidor. La restricción no depende solamente de ocultar botones en la interfaz.
- Los cambios de rol y la creación de otros Superadmin están bloqueados desde la gestión ordinaria de usuarios.

## Puesta en marcha

Antes de operar, la Superadmin debe configurar:

1. Datos institucionales y usuarios Operador.
2. Empresas y convenios de nómina.
3. Requisitos documentales de afiliación y flujo de aprobación.
4. Porcentaje de usura vigente para cada período aplicable.
5. Períodos de cobro y medios de pago.
6. Nombres definitivos de los documentos de crédito y plantillas institucionales.

## Reglas de seguridad

- No active un módulo financiero sin un producto o flujo aprobado.
- Proteja la cuenta Superadmin y mantenga sus credenciales fuera del programa.
- Revise la bitácora antes de aprobar, rechazar, desembolsar o anular movimientos.
- Configure copias de seguridad de MySQL desde el panel del proveedor.

## Estado de módulos

- Las solicitudes del Operador se aplican solo después de la aprobación de la Superadmin.
- La solicitud de crédito distingue libranza e independiente. Los desprendibles, la certificación laboral y la declaración de renta se cargan en el expediente privado; la aprobación se bloquea hasta que la Superadmin custodie los soportes obligatorios. Para independientes, la Superadmin deja registrado si exige uno o dos codeudores.
- La instalación parte sin asociados, saldos, solicitudes, pagos, pagarés ni relaciones de cobro de ejemplo. El primer inicio muestra ceros y estados vacíos hasta ingresar datos reales.
- Al aprobar un crédito, la Superadmin u Operador inicia el desembolso indicando las fechas reales. La aprobación de la Superadmin deja el crédito desembolsado y genera el plan mensual con tasa fija del 2% sobre saldo pendiente; la última cuota ajusta los centavos de redondeo.
- Las cuotas programadas aparecen en Cartera. En Pagos se puede vincular un recaudo a una cuota, y el sistema actualiza su saldo pagado; los pagos generales quedan en el historial sin alterar cuotas.
- Los documentos del pagaré se guardan fuera de la carpeta pública y su descarga requiere una sesión autorizada. Cada pagaré muestra cuáles de los diez formatos faltan; la lista informa y no bloquea ninguna operación.
- Nómina permite preparar la relación por empresa para el día 10 o 20, agregar los conceptos reales por asociado, descargar un CSV y registrar el recaudo por línea. El valor por aporte, convenio y período se ingresa explícitamente porque FEGCON no definió una tarifa fija; para una cuota quincenal, el detalle del crédito muestra la mitad de la cuota mensual.
- El sistema no envía WhatsApp automáticamente. El envío al asociado y a la empresa se realiza por los canales actuales; el CSV sirve para preparar la relación de libranza.
- La tasa de usura debe cargarse por período antes de estimar intereses de mora. Sin tasa registrada, el sistema no presenta una mora calculada.
- Actualizar los archivos del sitio conserva los registros de la base instalada. Para empezar con una base vacía se debe instalar sobre una base MySQL nueva; el instalador no elimina datos existentes.
