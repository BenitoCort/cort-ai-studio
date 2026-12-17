# Cort AI Studio 1.3.10

Plugin de WordPress para generar borradores de blog y crear o modificar páginas nativas de Elementor mediante propuestas con vista previa, aprobación y respaldo. Requiere WordPress 6.5 o posterior, PHP 8.1 o posterior y un proyecto de OpenAI API con acceso a los modelos elegidos. Elementor es opcional para Blog Writer y necesario para AI Page Builder.

La navegación incluye Dashboard, AI Blog Writer, AI Page Builder, AI SEO Optimizer, Coming Soon y Settings. Create Page combina el diseño y el contenido en un plan para Elementor y genera borradores editables con composiciones adaptadas al objetivo de la página. El selector visual ofrece Modern, Classic, Elegant, Minimalist, Bold y una opción automática. El generador combina introducciones editoriales, servicios con imágenes, beneficios con separadores, procesos y perfiles de equipo. Create Page ofrece GPT-6.1 Terra y GPT-6.2 Sol. Elementor y sus extensiones, incluido PRO Elements, aportan los widgets y controles disponibles. [Arquitectura, compatibilidad y pruebas de AI Page Builder](docs/page-builder.md).

**Do not generate images** conserva las ubicaciones de imagen previstas en el diseño. AI Page Builder usa las imágenes seleccionadas o las coincidencias de la biblioteca según las opciones del formulario. Las ubicaciones restantes conservan sus proporciones con widgets Image nativos vacíos. La vista previa identifica esos espacios y el resultado indica cuántos quedan en cada sección. Después de aprobar el borrador, abre **Edit in Elementor** y elige las imágenes desde la Biblioteca de medios.

AI SEO Optimizer analiza páginas y entradas de WordPress y propone un título SEO y una metadescripción. Image Alt Text Manager analiza los píxeles de los adjuntos con GPT-6 Luna o GPT-6.1 Terra y genera alternativas individuales o en lote para revisar y guardar. El módulo guarda los metadatos SEO aprobados en Rank Math, Yoast SEO o Cort AI Studio. [Uso, alcance del guardado y pruebas de AI SEO Optimizer](docs/seo-optimizer.md).

## Instalar y configurar

1. En **Plugins → Añadir nuevo → Subir plugin**, carga el ZIP de **Cort AI Studio** y activa el plugin.
2. Abre **Cort AI Studio → Settings**. Introduce una clave de proyecto de OpenAI API y guarda los ajustes.
3. Presiona **Test Connection**. La prueba comprueba el acceso al modelo guardado, el catálogo visible para la clave, la respuesta de WordPress REST y los datos de PHP. Usa consultas de metadatos que no consumen tokens.
4. Completa **Website Content Profile** con los servicios, el público, las ubicaciones, la voz y la llamada a la acción del negocio. Puedes guardar tonos predeterminados para AI Blog Writer junto a **Brand voice**. Usa información confirmada, apta para enviar a OpenAI durante la generación.
5. Abre **AI Blog Writer**, introduce el tema y elige el modelo, la extensión y las opciones. Marca los tonos que quieras combinar o deja la selección vacía para usar la voz predeterminada. Presiona **Generate Article**.
6. Abre el resultado con **Edit Post** o **Preview Post**. Revisa el texto, las citas, las imágenes y los metadatos. Publica desde el editor de WordPress cuando esté listo.

Para configurar la clave desde el servidor, puedes definir esta constante en **wp-config.php** antes de la línea que carga **wp-settings.php**. La constante tiene prioridad sobre la clave guardada en Settings.

~~~php
define('CORT_AI_STUDIO_OPENAI_API_KEY', 'TU_CLAVE_API_DE_OPENAI');
~~~

La clave guardada en Settings se almacena en una opción de WordPress sin autoload. El panel muestra un valor enmascarado. Las solicitudes a OpenAI salen del servidor PHP. El generador está disponible para administradores y editores, y los ajustes requieren permiso para administrar opciones. La generación de imágenes también exige permiso para subir archivos.

## Funciones incluidas

| Función | Comportamiento |
| --- | --- |
| Generación de artículos | GPT-6 Luna y GPT-6.1 Terra admiten Medium, High y Max. El artículo puede escribirse en inglés o español. La longitud personalizada admite de 300 a 3,000 palabras como objetivo. |
| Edición en WordPress | Crea una entrada de tipo **post**, en estado **Draft**, con slug, introducción, encabezados, listas, conclusión y llamada a la acción. WordPress controla la publicación manual. |
| Enlaces internos | Selecciona hasta diez entradas o páginas relacionadas, publicadas y sin contraseña. Revalida su estado y URL cuando guarda el borrador. |
| Búsqueda externa | La búsqueda web opcional aporta hasta tres citas enlazadas en el cuerpo. Si ninguna se pudo enlazar en su párrafo, añade una fuente verificada en Recursos. El resultado avisa si la búsqueda falla o el borrador se guarda sin citas utilizables. |
| SEO y taxonomías | Limita el título SEO a 50 caracteres y la descripción a 150. Guarda ambos en Yoast SEO o Rank Math si están activos y en metadatos propios. Con Rank Math, escribe la palabra clave principal y ajusta su título SEO con una power word del idioma del artículo. Usa categorías existentes y asigna etiquetas. |
| Imágenes | GPT Image 2.6 Flare genera hasta una destacada y dos para el contenido. Admite calidad Low, Medium y High, con formato horizontal, cuadrado o vertical. Guarda JPEG con título y alt en la Biblioteca de medios y copia el alt al bloque de imagen del artículo. |
| Consumo | Registra el usuario, la fecha, el modelo, el estado, el artículo, los tokens, las imágenes, las búsquedas y el costo estimado en USD. El Dashboard muestra el historial y los totales. |
| AI Page Builder | Planificación visual y composición en dos solicitudes, jerarquía tipográfica, once patrones de sección, tarjetas, overlays, gradientes, hover y movimiento reducido. Tres tamaños responsive, selección contextual de medios sin repetición por defecto y comprobaciones antes del guardado. Permite elegir Default, Full Width o Canvas para páginas nuevas; conserva el layout de las existentes. |
| AI SEO Optimizer | Título SEO, metadescripción y alternativas basadas en visión, con selección masiva, revisión y respaldo. Compatibilidad con WordPress clásico, Gutenberg, Elementor Classic y Flexbox. |

En **Image generation → Visual Diversity**, **Enhanced Diversity** planifica una idea para la destacada y una para cada sección ilustrada. Usa conceptos de imágenes recientes y relacionadas del sitio para variar escenas y encuadres dentro de su estilo de marca. **Standard** usa la planificación convencional. [Planificación de imágenes, historial y pruebas](docs/blog-writer-images.md).

El generador inicia con SEO y enlaces internos activados. La búsqueda externa y las imágenes se activan en cada artículo. El título y la descripción SEO propios quedan disponibles para edición y copia. Su publicación en el HTML público se gestiona desde un plugin SEO o la configuración del tema.

En **Writing tones**, el contador y **Combined Editorial Voice** se actualizan al marcar o desmarcar tonos. **Clear selection** vuelve a la voz predeterminada y **Restore defaults** marca los tonos predeterminados cuando hay alguno. Si la selección queda vacía, el generador usa los tonos guardados en el perfil, sus preferencias editoriales de texto libre o **Professional**, en ese orden. Las instrucciones adicionales del artículo tienen prioridad. La solicitud de texto existente combina los tonos en una voz coherente. Una generación en curso recupera su selección y sus valores predeterminados guardados al iniciarla.

Si se proporciona una frase clave, el resultado muestra su densidad en el cuerpo guardado, calculada como coincidencias completas divididas por palabras visibles. Rank Math calcula su puntuación con sus propias reglas y usa el idioma configurado en WordPress para la prueba de power words.

## Recuperar una generación y controlar el costo

La generación avanza por solicitudes independientes mientras **AI Blog Writer** está abierto. Si sales, puedes reabrirlo y elegir **Resume Operation**. El sitio admite una generación activa a la vez. El autor de la solicitud y los administradores pueden retomarla. El borrador se guarda antes de pedir las imágenes. Si falla la inserción de una imagen ya guardada, puedes encontrarla en la Biblioteca de medios. Cuando la subida es recuperable, puedes reintentar el guardado de la imagen sin generar otra.

El panel muestra las etapas persistidas y las acciones disponibles. Si una solicitud de generación quedó sin confirmar, revisa el consumo antes de autorizar **Retry Failed Step**. Activa **Require verified sources before writing** si el artículo debe detenerse cuando la investigación web no entrega citas utilizables. Los administradores pueden consultar y copiar informes desde **Settings → Error History**. [Diagnóstico y recuperación](docs/reliability.md).

El límite inicial es **0.75 USD por artículo**. Puedes ajustarlo en **Settings → Images and spending**. El valor 0 desactiva el control. El plugin comprueba la estimación antes de iniciar solicitudes facturables. Puedes actualizar las tarifas en **Cost estimate rates**. Los tokens medidos y las tarifas configuradas calculan el importe mostrado. La búsqueda, las imágenes y las solicitudes con uso incompleto pueden hacer variar la facturación real.

Las etapas de texto y búsqueda solicitan el modo de ejecución en segundo plano de OpenAI con `store: false`. Ese modo conserva temporalmente los datos necesarios para recuperar la respuesta, de acuerdo con las políticas del proyecto. La etapa de imagen sigue sujeta al tiempo máximo que permita el hosting por solicitud. [Modo en segundo plano de OpenAI](https://developers.openai.com/api/docs/guides/background) · [Precios de OpenAI](https://developers.openai.com/api/docs/pricing)

## Arquitectura y desarrollo

| Archivo o módulo | Responsabilidad |
| --- | --- |
| `cort-ai-studio.php`, `src/Plugin.php` | Arranque, activación, carga de clases y registro de módulos. |
| `src/Admin.php`, `src/Settings.php`, `src/Rest.php` | Panel, preferencias del sitio, permisos y rutas REST autenticadas con nonce. |
| `src/OpenAI.php`, `src/Sources.php`, `src/Article.php` | Transporte HTTP, selección de fuentes, esquema JSON y render de bloques. |
| `src/Diagnostics.php`, `src/ErrorHistory.php`, `src/Progress.php`, `src/Retry.php` | Clasificación, historial, estados de recuperación y política de reintentos. |
| `src/Writer.php`, `src/Jobs.php`, `src/Usage.php` | Flujo por etapas, recuperación, persistencia y cálculo de consumo. |
| `src/Drafts.php`, `src/Images.php` | Entradas, metadatos SEO, taxonomías y archivos de medios de WordPress. |
| `src/VisualPlanning.php`, `src/VisualSimilarity.php`, `src/VisualHistory.php` | Dirección de cada imagen, comparación de escenas y registro en la Biblioteca de medios. |
| `src/SeoOptimizer/` | Análisis semántico, generación en segundo plano, caché, integración SEO y guardado verificado de metadatos aprobados. |
| `views/`, `assets/` | Páginas administrativas y controles del navegador. |

El código PHP usa el namespace `CortAIStudio`. La activación crea una tabla con el prefijo de cada sitio para rastrear y recuperar operaciones. Las llamadas a OpenAI pasan por `OpenAI`. Los modelos y los idiomas de contenido se registran en `Settings`. Los módulos nuevos pueden registrarse en `Plugin::boot()` con rutas y permisos propios.

La base visual de wp-admin vive en `assets/admin.css` bajo `.cort-ai`. Las pantallas secundarias comparten encabezados, formularios, tablas, estados y resultados mediante `assets/admin-modules.css`. La cuadrícula y el encabezado del Dashboard se definen en `assets/dashboard.css`. [Sistema visual y componentes de wp-admin](docs/admin-ui.md).

El Dashboard cuenta páginas aprobadas y guardados de SEO con respaldo. Los totales de imágenes, tokens y costo usan los registros de AI Blog Writer y AI Page Builder disponibles para la cuenta. El consumo de AI SEO Optimizer se consulta por documento en su pantalla.

Para trabajar en el código, copia el directorio `cort-ai-studio` a `wp-content/plugins` de un entorno de desarrollo. La carpeta completa es la raíz que debes conservar al empaquetar el ZIP. El plugin carga PHP, JavaScript y CSS directamente desde sus archivos y funciona con la instalación estándar de WordPress.

El paquete instalable se genera en `dist/cort-ai-studio-<versión>.zip` con una carpeta raíz `cort-ai-studio/`. Incluye `cort-ai-studio.php`, `README.md`, `readme.txt` y los directorios `assets`, `docs`, `src` y `views`. Los archivos de pruebas permanecen en el repositorio.

~~~bash
find cort-ai-studio -name '*.php' -type f -exec php -l {} \;
node --check cort-ai-studio/assets/admin.js
~~~

## Pruebas y validación en tu sitio

Se comprobó la sintaxis de PHP 8.1 y JavaScript, y se ejecutó el flujo de integración en **WordPress 6.5.5 con PHP 8.1.34**. Las pruebas de WordPress usaron respuestas de prueba controladas para verificar la creación del borrador y de sus adjuntos, bloques, SEO, enlaces permitidos, permisos, nonces, control de duplicados, presupuesto y recuperación ante fallos. Gutenberg validó los 43 bloques del borrador de prueba. Yoast SEO 23.5 y Rank Math 1.0.239 leyeron de sus campos nativos el título y la descripción generados. Las pruebas del JavaScript del panel comprobaron los controles del formulario, el resultado y el enmascarado de la clave.

La ejecución real con una clave de OpenAI sigue pendiente de validación. Para probarla, guarda tu clave y usa **Test Connection**. Genera un artículo corto con **Luna / Medium** y verifica el borrador y sus métricas. Luego genera otro con **Terra**, búsqueda externa y una imagen destacada. Comprueba las citas, el título y el texto alternativo del archivo en la Biblioteca de medios, y la vista previa del artículo. Si tienes Yoast o Rank Math, abre su panel en el borrador para revisar los campos SEO.

La prueba `tests/blog-writer-seo.php` usa respuestas simuladas y relee los borradores guardados en inglés y español. Comprueba los tonos enviados, la validación REST y las etapas del proveedor. Usa el entorno local aislado descrito en la [guía de pruebas](docs/page-builder.md#verification), con un JPEG en `CORT_AI_TEST_JPEG`. Ejecuta `php tests/blog-writer-seo.php` con Rank Math activo y `php tests/blog-writer-seo.php yoast` con Yoast activo. `php tests/reliability.php` comprueba la recuperación de listas de tonos y operaciones anteriores con un solo tono. `node tests/reliability-browser.mjs` comprueba el selector con teclado y distintos anchos de pantalla, el guardado de preferencias y la recarga de la operación.
