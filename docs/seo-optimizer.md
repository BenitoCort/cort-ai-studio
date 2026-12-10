# AI SEO Optimizer

AI SEO Optimizer trabaja con páginas y entradas de WordPress clásico, Gutenberg y Elementor Classic o Flexbox. La pantalla está disponible para administradores y editores de Cort AI Studio. Cada operación comprueba los permisos del documento y, para cambios globales, del archivo de la Biblioteca de medios.

## Revisar un documento

1. En **Cort AI Studio → AI SEO Optimizer**, selecciona una página o entrada y pulsa **Analyze Page**. En **Analyzed content** puedes revisar URL, slug, palabra clave, resumen y encabezados detectados.
2. Pulsa **Generate SEO Suggestions** para obtener en una solicitud un título y una metadescripción en el idioma del contenido. Edita los campos que quieras guardar y marca **Apply** en cada uno. Los límites son 50 caracteres para el título y 150 para la descripción.
3. En **Image Alt Text Manager**, filtra por **Missing Alt Text** o **All Images**. Selecciona las filas que quieras revisar y usa **Generate** por fila o **Generate Selected Alt Texts** para hasta 20 imágenes. Puedes escribir los valores manualmente. Para una imagen decorativa elige **Page-Specific Alt Text** y marca **Mark as decorative**.
4. Revisa el alcance de cada cambio, confirma la selección y pulsa **Save Approved Changes**. Puedes guardar los metadatos SEO, los alt o ambos.

## Alcance del guardado

- **Rank Math** guarda el título y la descripción con sus campos nativos. Si Rank Math y Yoast SEO están activos, se elige Rank Math.
- **Yoast SEO** guarda los campos nativos y su mecanismo de indexación procesa los cambios de metadatos.
- **Cort AI Studio** conserva los valores en metadatos propios si falta un plugin SEO. El tema y los plugins activos determinan las etiquetas que se publican en la cabecera.
- **Attachment Alt Text** edita el campo nativo de la Biblioteca de medios. Afecta a los usos que heredan el alt del adjunto. Los bloques Gutenberg con su propio alt y los usos con un ajuste de página conservan el texto de esa ubicación.
- **Page-Specific Alt Text** guarda un ajuste en el documento para bloques Image y HTML estático identificables, y widgets Image e Image Box de Elementor. El ajuste se aplica al atributo alt en el HTML de esa página. El documento fuente conserva sus bloques, widgets, estilos y referencias. Los editores de Gutenberg y Elementor conservan sus controles originales. Revisa el alt específico desde AI SEO Optimizer y en el HTML de la página.
- Los fondos decorativos aparecen en **All Images**. El inventario prioriza las imágenes y widgets registrados con datos locales, incluidos galerías, carruseles y fondos clásicos. El análisis de widgets Atomic, referencias reutilizables dinámicas y contenido generado por shortcodes es parcial. Los usos identificados con seguridad muestran sus alcances disponibles.

Cada guardado vuelve a comprobar la versión del documento y de los adjuntos seleccionados. Si detectas una edición concurrente, vuelve a analizar antes de aprobar. Los cambios verificados devuelven un ID de respaldo. Para recuperación administrativa, WordPress conserva los valores anteriores exactos, los IDs afectados y el usuario en el metadato privado `_cort_ai_seo_backup_<ID>` del documento. Un guardado conjunto requiere las tablas `posts` y `postmeta` en InnoDB para poder revertir la transacción ante un error.

## Uso de OpenAI

El módulo reutiliza la clave, las tarifas, el presupuesto y partes del Website Content Profile de Cort AI Studio. GPT-6 Luna y GPT-6.1 Terra usan razonamiento Low. El payload contiene texto semántico extraído en PHP y responde con un esquema compacto. El módulo compara títulos con otros documentos públicos y puede usar un título alternativo si detecta una coincidencia.

Para imágenes, el primer intento usa el alt existente, el nombre del archivo, los datos del adjunto y el contexto. Si la evidencia es insuficiente, puedes autorizar **Use Vision for Selected Images**. Cada solicitud admite hasta cuatro imágenes locales JPEG, PNG o WebP de hasta 1.5 MB por archivo. Una imagen servida solo desde un sistema remoto se puede revisar manualmente.

Las sugerencias se reutilizan según el modelo y el contexto analizado. Puedes retomar una solicitud en curso con **Resume Generation**. El panel muestra los tokens registrados y el coste estimado por documento. La ejecución en segundo plano usa `store: false` y la retención temporal de OpenAI para recuperar la respuesta. [Modo en segundo plano de OpenAI](https://developers.openai.com/api/docs/guides/background).

## Pruebas locales

Usa una instalación desechable con las salvaguardas de [AI Page Builder](page-builder.md). Configura `CORT_AI_TEST_WP_ROOT` y `CORT_AI_TEST_JPEG`. Ejecuta `php tests/seo-optimizer.php` con `CORT_AI_TEST_SEO_PROVIDER=local`, `rank_math` o `yoast`, según los plugins activos. El script simula Responses API y genera documentos publicados de prueba en WordPress. Para probar el HTML de Rank Math o Yoast, completa la configuración inicial del plugin activo. Usa la línea `FIXTURE` como JSON de `CORT_AI_TEST_SEO_FIXTURE` para `node tests/seo-optimizer-http.mjs` con el servidor loopback de pruebas activo y `CORT_AI_TEST_HTTP` configurado.

La validación de 1.3.5 usó WordPress 7.1.5, PHP 8.2.12, Elementor 4.4.0, Rank Math 1.0.283 y Yoast SEO 29.0. Se verificaron los campos nativos en el editor, la cabecera HTML por proveedor y el alt público de Gutenberg y Elementor. En Chrome se probó la interfaz a 1440, 820 y 390 px. Los casos con IA usaron respuestas simuladas. La calidad, la latencia y la facturación del proveedor quedan por medir con una clave real.
