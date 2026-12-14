# AI SEO Optimizer

AI SEO Optimizer trabaja con páginas y entradas de WordPress clásico, Gutenberg y Elementor Classic o Flexbox. La pantalla está disponible para administradores y editores de Cort AI Studio. Cada operación comprueba los permisos del documento y, para cambios globales, del archivo de la Biblioteca de medios.

## Revisar un documento

1. En **Cort AI Studio → AI SEO Optimizer**, selecciona una página o entrada y pulsa **Analyze Page**. En **Analyzed content** puedes revisar URL, slug, palabra clave, resumen y encabezados detectados.
2. Pulsa **Generate SEO Suggestions** para obtener en una solicitud un título y una metadescripción en el idioma del contenido. Edita los campos que quieras guardar y marca **Apply** en cada uno. Los límites son 50 caracteres para el título y 150 para la descripción.
3. En **Image Alt Text Manager**, elige **Missing Alt Text** o **All Images**. **Select All** y **Deselect All** actúan sobre el listado filtrado, que incluye hasta 300 ubicaciones sin paginación. En **Missing Alt Text**, **Select All** omite los usos decorativos y las filas cuyo alt actual contiene texto. Puedes seleccionar estas últimas individualmente si quieres mejorar un alt genérico.
4. Usa **Generate** por fila o **Generate Selected Alt Texts**. El progreso muestra los resultados generados, pendientes y fallidos por ubicación. Usa **Retry Failed Images** para volver a intentar los fallos del filtro actual o **Retry** en una sola fila. **Resume Generation** recupera una cola en curso.
5. Edita **Proposed Alt Text** y marca **Apply this alt text** en cada fila que quieras guardar. Para una imagen decorativa elige **Page-Specific Alt Text** y marca **Mark as decorative**. Si estás sustituyendo un alt existente, marca **Replace existing alt text**. Revisa el alcance y pulsa **Save Approved Changes** después de confirmar la aprobación. Puedes guardar una fila, hasta 100 juntas, los metadatos SEO o ambos.

## Alcance del guardado

- **Rank Math** guarda el título y la descripción con sus campos nativos. Si Rank Math y Yoast SEO están activos, se elige Rank Math.
- **Yoast SEO** guarda los campos nativos y su mecanismo de indexación procesa los cambios de metadatos.
- **Cort AI Studio** conserva los valores en metadatos propios si falta un plugin SEO. El tema y los plugins activos determinan las etiquetas que se publican en la cabecera.
- **Attachment Alt Text** edita el campo nativo de la Biblioteca de medios. Afecta a los usos que heredan el alt del adjunto. Los bloques Gutenberg con su propio alt y los usos con un ajuste de página conservan el texto de esa ubicación.
- **Page-Specific Alt Text** guarda un ajuste en el documento para bloques Image y HTML estático identificables, y widgets Image e Image Box de Elementor. El ajuste se aplica al atributo alt en el HTML de esa página. El documento fuente conserva sus bloques, widgets, estilos y referencias. Los editores de Gutenberg y Elementor conservan sus controles originales. Revisa el alt específico desde AI SEO Optimizer y en el HTML de la página.
- Los bloques duplicados con marcado idéntico y sin un identificador de ubicación inequívoco admiten el alcance de adjunto. La generación puede proponer textos distintos para sus contextos.
- Los fondos decorativos aparecen en **All Images**. El inventario prioriza las imágenes y widgets registrados con datos locales, incluidos galerías, carruseles y fondos clásicos. El análisis de widgets Atomic, referencias reutilizables dinámicas y contenido generado por shortcodes es parcial. Los usos identificados con seguridad muestran sus alcances disponibles.

Cada guardado vuelve a comprobar la versión del documento y de los adjuntos seleccionados. Si detectas una edición concurrente, vuelve a analizar antes de aprobar. Los cambios verificados devuelven un ID de respaldo. Para recuperación administrativa, WordPress conserva los valores anteriores exactos, los IDs afectados y el usuario en el metadato privado `_cort_ai_seo_backup_<ID>` del documento. Un guardado conjunto requiere las tablas `posts` y `postmeta` en InnoDB para poder revertir la transacción ante un error.

## Uso de OpenAI

El selector **Image model** usa **GPT-6 Luna** (`gpt-6-luna`) por defecto y ofrece **GPT-6.1 Terra** (`gpt-6.1-terra`) para usos que requieren mayor precisión visual. Ambos admiten imágenes y respuestas estructuradas en Responses API. El módulo de imágenes usa razonamiento `none` y el modelo elegido durante toda la cola, incluidos los reintentos de detalle. El selector de metadatos SEO conserva su propio modelo con razonamiento `low`. [Luna](https://developers.openai.com/api/docs/models/gpt-6-luna), [Terra](https://developers.openai.com/api/docs/models/gpt-6.1-terra), [entradas de imagen](https://developers.openai.com/api/docs/guides/images-vision).

En versiones anteriores, **Generate** enviaba metadatos de imagen y el análisis visual exigía usar un segundo botón. Desde 1.3.7, **Generate** valida el adjunto y envía directamente un elemento `input_image` con sus bytes codificados en Base64. El complemento prefiere un tamaño reducido de WordPress, admite JPEG, PNG y WebP estáticos de hasta 2 MB, 8 megapíxeles y 4096 píxeles por lado, y omite perfiles EXIF, comentarios y otros metadatos no visuales. Si faltan los archivos locales, puede recuperar un adjunto publicado mediante su URL HTTPS pública, sin credenciales. Los archivos inaccesibles, firmados, sin adjunto legible o de formato incompatible se pueden describir manualmente.

La cola analiza un archivo por solicitud y puede sugerir alt para hasta cuatro de sus ubicaciones a la vez. Cada ubicación recibe contexto breve del encabezado, texto cercano, pie de imagen y función de enlace cuando están disponibles. La respuesta usa un esquema compacto y admite alternativas completas de hasta 125 caracteres. Una sola solicitud con detalle `high` se realiza cuando `low` deja una duda que una imagen más detallada puede resolver. La caché por documento reutiliza las observaciones visuales del mismo archivo y modelo para otros contextos, y reutiliza la sugerencia ya generada cuando el contexto y la imagen coinciden.

El módulo comparte la clave, las tarifas y el límite estimado por generación con Cort AI Studio. Antes de cada llamada se comprueba el presupuesto restante de la cola. El panel acumula los tokens devueltos y el costo estimado por documento. OpenAI cuenta la imagen como tokens de entrada. La ejecución en segundo plano usa `store: false` y la retención temporal de OpenAI para recuperar la respuesta. [Precios](https://developers.openai.com/api/docs/pricing), [modo en segundo plano](https://developers.openai.com/api/docs/guides/background).

## Pruebas locales

Usa una instalación desechable con las salvaguardas de [AI Page Builder](page-builder.md). Configura `CORT_AI_TEST_WP_ROOT` y `CORT_AI_TEST_JPEG`, y habilita GD con soporte JPEG, PNG y WebP en PHP. Ejecuta `php tests/seo-optimizer.php` con `CORT_AI_TEST_SEO_PROVIDER=local`, `rank_math` o `yoast`, según los plugins activos. La suite intercepta Responses API, inspecciona los bytes enviados y crea documentos de prueba en WordPress. Para probar el HTML de Rank Math o Yoast, completa la configuración inicial del plugin activo.

Usa la línea `FIXTURE` como JSON de `CORT_AI_TEST_SEO_FIXTURE` con el servidor loopback de pruebas activo y `CORT_AI_TEST_HTTP` configurado. `node tests/seo-optimizer-http.mjs` verifica el HTML público. `node tests/seo-optimizer-browser.mjs` requiere también `CORT_AI_TEST_PLAYWRIGHT` y `CORT_AI_TEST_CHROME`. El navegador comprueba la selección, un lote de 20, el reintento de una sola fila y el guardado aprobado. Ejecuta esta prueba contra una nueva fixture, ya que guarda una sugerencia.

La validación de 1.3.7 se ejecutó en WordPress 7.1.5 con PHP 8.2.12, Elementor 4.4.0 y PRO Elements 4.3.2. Se comprobó el HTML público con los metadatos locales, Rank Math 1.0.285 y Yoast SEO 29.2-RC1. Las pruebas de visión usaron OpenAI simulado, un logotipo de prueba y fotografías de producto y servicio con licencia CC0. Queda por medir la calidad, la latencia y la facturación con una cuenta real. [Fotografía de bicicleta](https://commons.wikimedia.org/wiki/File:Bicycle_at_a_mountain_bike_park.jpg), [fotografía del taller](https://commons.wikimedia.org/wiki/File:Reparador_de_bicicletas_en_taller.jpg).

## Ideas futuras

Explorar PageSpeed Insights y Lighthouse para auditorías de rendimiento, CrUX para métricas de campo, Google Search Console para rendimiento orgánico y Google Analytics para actividad de usuarios.
