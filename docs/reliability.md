# Diagnóstico y recuperación en Cort AI Studio 1.3.8

## Hallazgos y cambios

- El cliente descartaba los detalles del `WP_Error` de WordPress y devolvía el mismo mensaje para fallos de DNS, TLS, red y timeout. Los errores HTTP conservaban un código genérico sin el estado, los identificadores del proveedor o `Retry-After`. Varios módulos convertían el error en texto antes de registrar la etapa. El informe centralizado conserva evidencia estructurada y usa explicaciones predefinidas para evitar divulgar contenido del proveedor.
- Blog Writer protegía los pasos con un bloqueo y recuperaba borradores por su GUID, pero saltaba imágenes fallidas y terminaba ciertas generaciones aunque se pudiera recuperar la respuesta. Page Builder podía desechar el plan si fallaba la vista previa. SEO Optimizer usaba una espera fija para reintentar lotes fallidos. Ahora el estado recuperable conserva el trabajo producido y distingue entre consultar una respuesta existente, reintentar un guardado y enviar una solicitud facturable nueva.
- El registro podía sumar una tarifa de planificación de imagen aunque faltaran las mediciones. El consumo medido se agrega por ID de respuesta o por solicitud/ubicación de imagen. Si falta información, la interfaz muestra el subtotal calculable y advierte sobre el resto. Los presupuestos reservan el costo posible de los envíos sin confirmar. Los valores históricos se conservan con sus indicadores originales de consumo incompleto.

## Uso y acceso

Cada pantalla presenta las etapas y los avisos de la operación. **Technical Details** y **Copy Diagnostics** muestran el código, los IDs disponibles, el estado HTTP, el modelo, el razonamiento, el tiempo transcurrido, la espera y el estado de consumo. El informe omite datos ausentes y conserva las mediciones de valor cero. Settings guarda hasta 100 informes por sitio en una opción sin autoload. **Error History** requiere la capacidad `manage_options` de WordPress y el nonce REST. Permite filtrar por módulo o tipo y limpiar todos los informes con confirmación.

| Categoría | Ejemplos de evidencia |
| --- | --- |
| Conexión | Timeout de transporte, DNS, certificado TLS, conexión rechazada o red interrumpida |
| OpenAI API | Clave, autenticación, permisos, cuota, rate limit, modelo, parámetros, longitud de contexto, estado del servicio |
| Generación | ID no recuperable, respuesta incompleta, rechazo, JSON, validación de estructura, formato, investigación e imágenes |
| WordPress | Permisos, nonce, REST, base de datos, borradores, metadatos, biblioteca de medios, validación de Elementor y vista previa |
| Hosting | Fatal de PHP por memoria o tiempo, tamaño de solicitud, política de salida, timeout del gateway y evidencia explícita de WAF |

WordPress conserva los borradores, las propuestas y las sugerencias dentro de sus registros existentes. El historial de diagnóstico guarda campos seleccionados y no recibe el contenido enviado a OpenAI. Una imagen JPEG validada de hasta 4 MiB codificados puede quedar temporalmente en un transient de WordPress con caducidad de dos horas para recuperar una subida. La duración efectiva depende de la caché del sitio. Los archivos más grandes, los que la caché no admite y los que expiran pueden requerir continuar sin la imagen. El borrador o la propuesta sigue disponible.

**Retry Failed Step** se ofrece en los pasos que se pueden ejecutar de nuevo. Las solicitudes rechazadas explícitamente por un rate limit temporal, ciertos fallos previos al envío y las consultas seguras pueden usar hasta tres reintentos automáticos con espera exponencial, jitter y respeto de `Retry-After`. Un timeout o un error de servidor en un POST facturable puede haber generado consumo. La interfaz exige confirmación antes de repetirlo. **Resume Operation** recupera el checkpoint o consulta el Response ID existente. **Cancel Operation** cancela el procesamiento local e intenta cancelar la respuesta remota si existe un ID utilizable. Ante cancelación remota incierta, la interfaz indica que pueden quedar cargos. La aprobación y el respaldo de Elementor siguen siendo necesarios para aplicar cambios.

**Test Connection** consulta el modelo guardado y el catálogo visible para la clave. También muestra la respuesta de WordPress REST, PHP, cURL, límites y resultados TLS observados. El catálogo indica visibilidad para la clave. La verificación de herramientas, permisos de generación y límites del proxy requiere ejecutar el flujo correspondiente en un entorno autorizado.

## Evaluación de OpenAI Background Mode

Se mantuvo el flujo anterior para Responses API con `background: true`, `store: false` y la ventana interactiva predeterminada. WordPress persiste el Response ID antes de procesar el resultado, libera cada solicitud PHP y consulta el estado en peticiones posteriores. Al reabrir la interfaz, el módulo puede continuar con el mismo ID. Ante un resultado terminal, registra el uso informado y valida o recupera el contenido. Si la API ya no encuentra el ID, el plugin identifica el resultado como no recuperable y pide confirmación cuando proceda volver a enviarlo. La documentación admite polling por ID y cancelación para respuestas en segundo plano. [Background Mode](https://developers.openai.com/api/docs/guides/background) · [Cancelación](https://developers.openai.com/api/reference/resources/responses/methods/cancel).

OpenAI documenta compatibilidad de Responses API con los modelos de texto GPT-6 Luna, GPT-6.1 Terra y GPT-6.2 Sol. El flujo usa `web_search` para investigación y entradas visuales con los modelos de visión de SEO. El acceso y los parámetros permitidos dependen de la cuenta y del modelo. La generación de JPEG del plugin usa el endpoint separado `/images/generations`, que sigue siendo síncrono. [GPT-6 Luna](https://developers.openai.com/api/docs/models/gpt-6-luna) · [GPT-6.1 Terra](https://developers.openai.com/api/docs/models/gpt-6.1-terra) · [GPT-6.2 Sol](https://developers.openai.com/api/docs/models/gpt-6.2-sol) · [Web search](https://developers.openai.com/api/docs/guides/tools-web-search) · [Image generation](https://developers.openai.com/api/docs/guides/image-generation).

La ventana predeterminada usa los límites normales de solicitudes y tokens. La guía de datos indica aproximadamente diez minutos de almacenamiento temporal para recuperar resultados con la ventana predeterminada, incluso con `store: false`. Las ventanas beta de dos y ocho horas usan reglas distintas de almacenamiento y límites. Esta versión conserva la política previa y no incorpora esas ventanas, webhooks ni cambios en retención. Si el proyecto tiene requisitos especiales o Zero Data Retention, revisa su configuración antes de habilitar estos flujos. [Controles de datos](https://developers.openai.com/api/docs/guides/your-data) · [Rate limits](https://developers.openai.com/api/docs/guides/rate-limits).

Los tiempos del cliente responden a la fase. La entrega inicial de texto usa 15 segundos, con 20 segundos para investigación o planificación visual y 5 segundos adicionales con razonamiento alto. La consulta del resultado usa 12 segundos. Visión y SEO solicitan el trabajo en segundo plano. La petición síncrona de imagen usa 65, 90 o 110 segundos según calidad. PHP y el proxy del alojamiento pueden imponer límites menores. La verificación SSL sigue activa.

## Archivos y verificación

- Transporte, políticas, almacenamiento y métricas en `src/OpenAI.php`, `src/Diagnostics.php`, `src/ErrorHistory.php`, `src/Retry.php`, `src/Progress.php`, `src/Usage.php`, `src/Plugin.php`, `src/Rest.php` y `src/Admin.php`.
- Blog Writer y medios en `src/Writer.php`, `src/Article.php`, `src/Drafts.php` y `src/Images.php`.
- AI Page Builder en `src/PageBuilder/Blueprint.php`, `ElementorAdapter.php`, `Module.php`, `Rest.php` y `Service.php`.
- AI SEO Optimizer en `src/SeoOptimizer/Generator.php`, `ImageSource.php`, `ImageVision.php`, `Module.php` y `Service.php`.
- Interfaz en `assets/diagnostics.js`, `admin-modules.css`, `admin.js`, `page-builder.js`, `seo-optimizer.js` y las vistas `views/dashboard.php`, `page-builder.php`, `seo-optimizer.php`, `settings.php` y `writer.php`.
- Versión y documentación en `cort-ai-studio.php`, `README.md`, `readme.txt` y `docs/reliability.md`.
- Pruebas en `tests/reliability.php`, `reliability-browser.mjs`, `blog-writer-seo.php`, `integration.php`, `create-page-design.php`, `seo-optimizer.php` y `mock-provider.php`. Consulta la [configuración del sitio aislado](page-builder.md#verification).

```powershell
php -d memory_limit=512M tests/reliability.php
php -d memory_limit=512M tests/integration.php
php -d memory_limit=512M tests/blog-writer-seo.php
php -d memory_limit=512M tests/seo-optimizer.php
```

`tests/reliability-browser.mjs` usa el servidor HTTP aislado, el proveedor simulado y las mismas variables de Playwright de la [guía de verificación](page-builder.md#verification). Comprueba que una recarga recupera el trabajo en segundo plano, que el panel copia evidencia segura y que se puede conservar el borrador después del fallo de una imagen.

El ZIP de mantenimiento se genera en `dist/cort-ai-studio-1.3.8.zip`. La carpeta `cort-ai-studio/` incluye el archivo principal `cort-ai-studio.php`, de modo que WordPress puede actualizar la instalación existente.
