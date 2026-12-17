# Diversidad visual en AI Blog Writer

En **Image generation → Visual Diversity**, **Enhanced Diversity** es la opción predeterminada. **Standard** usa la planificación convencional y registra los adjuntos para las futuras generaciones que usen Enhanced Diversity. Al generar un artículo sin imágenes, el flujo de texto omite la consulta al historial.

## Planificación

En 1.3.9, AI Blog Writer pedía título, alt y un prompt libre para cada imagen. La solicitud indicaba dónde insertar las imágenes y transmitía el estilo del sitio. Sin conceptos anteriores ni una comprobación de similitud, podían repetirse sujetos, actividades y composiciones. El texto alternativo podía recibir una frase clave por PHP, incluso cuando el modelo había previsto otro sujeto.

Enhanced Diversity planifica todas las imágenes dentro de la solicitud del artículo. La destacada representa la idea central y las imágenes de contenido ilustran una idea del H2 al que pertenecen. La dirección de cada una incluye propósito, concepto, arquetipo, sujeto, acción, escenario, personas visibles, perspectiva, encuadre, composición, estilo y elementos de la escena. El modelo puede elegir cualquier arquetipo adecuado y proponer una segunda dirección cuando detecta una posible repetición. El Website Content Profile y el estilo de imagen orientan la estética y mantienen las escenas dentro de la industria y el público del sitio.

Antes de pedir una imagen, PHP compara los datos del plan con la selección de historial y con las demás imágenes del artículo. Normaliza la puntuación, palabras comunes y equivalencias como *top-down* y *overhead*. La comparación pondera el sujeto, la actividad, el escenario, los objetos y el tratamiento de cámara. Una coincidencia de estilo o de escenario por sí sola permite reutilizar ese elemento. Si la alternativa del plan mejora la variedad, el sistema usa su dirección, título y alt. Si persiste la coincidencia, puede reencuadrar el sujeto y conservar la idea que ilustra. El prompt final envía la dirección elegida, la ubicación editorial y el estilo del sitio.

El texto alternativo se guarda en el idioma del artículo y describe la escena elegida. La frase clave se usa cuando encaja en esa descripción. WordPress guarda el JPEG, el título y el alt en la Biblioteca de medios, asigna la imagen destacada e inserta las imágenes de contenido con su alt en los bloques nativos. La descripción se basa en la escena solicitada. La revisión de la fotografía renderizada sigue siendo editorial.

## Historial y recuperación

Cada imagen guardada tiene un registro privado en los metadatos de su adjunto. Contiene el identificador de la imagen y de su entrada, el tema, el espacio, la sección, el prompt exacto enviado y la fecha. En Enhanced Diversity también guarda los descriptores de la dirección elegida. WordPress usa las tablas del sitio actual. Para los adjuntos antiguos, Cort AI Studio identifica la relación con su entrada generada y recupera el título o el alt disponible, junto con la procedencia y la fecha. Los descriptores visuales ausentes quedan vacíos.

El generador examina hasta 60 adjuntos recientes. Ordena los registros por afinidad con el tema, la frase clave y los servicios del perfil, con prioridad para destacadas comparables a igualdad de puntuación. Selecciona hasta cuatro conceptos y hasta dos por entrada. OpenAI recibe solamente el tema abreviado y un resumen textual de cada concepto en la solicitud que escribe el artículo.

El trabajo de WordPress guarda los planes elegidos y registra el prompt exacto antes de solicitar cada imagen. El reintento de una etapa conserva ese prompt. Si existe un adjunto o el JPEG sigue en el almacenamiento temporal, la recuperación lo reutiliza. La escritura de historial se puede reintentar sobre el mismo adjunto. Cuando se pierde la respuesta de una solicitud de resultado incierto, Advanced Error Handling solicita confirmación antes de reenviarla.

## Consumo

Enhanced Diversity añade descriptores a la solicitud de texto existente y conserva una solicitud de imagen por espacio pedido. En la prueba de tres espacios con cuatro conceptos históricos, la solicitud de planificación creció 3,612 bytes. El estimador conservador del plugin calculó un incremento de $0.000361 USD con las tarifas Luna configuradas por defecto. Ese cálculo usa bytes como aproximación de tokens y mantiene el mismo máximo de salida.

Como referencia, 3,612 bytes de esta solicitud equivalen aproximadamente a 900–1,200 tokens de entrada. La salida estructurada puede añadir unos cientos de tokens según los espacios y las alternativas. El prompt final puede añadir unos 100–150 tokens de texto por imagen. Con las tarifas configuradas y hasta tres imágenes, el incremento estimado es inferior a $0.01 USD por artículo en escenarios similares. El uso facturado depende del modelo y la respuesta. El panel sigue usando el consumo que devuelve el proveedor.

## Verificación

`php tests/visual-diversity.php` usa una instalación descartable nueva y el JPEG de prueba descrito en la [guía del entorno local](page-builder.md#verification). Intercepta las llamadas al proveedor. Cubre cinco artículos de impresión comercial, artículos promocionales, ropa de marca, inventario y fulfillment. Comprueba el historial vacío y con entradas guardadas, temas casi idénticos, destacada sola, destacada y contenido, imágenes desactivadas, Standard, perfiles en inglés y español, conteo de solicitudes, recuperación y registro único por adjunto. En WordPress multisitio también comprueba que un sitio nuevo empieza con su propio historial.

`node tests/reliability-browser.mjs` verifica el selector, sus etiquetas y el valor enviado por el formulario en el navegador con respuestas simuladas. `php tests/blog-writer-seo.php` comprueba metadatos y bloques con Rank Math o Yoast en la instalación de prueba.

Las pruebas automatizadas verifican planes, prompts, alt y colocación en WordPress con un JPEG de prueba. Queda pendiente evaluar la diversidad, la relevancia y la estética en fotografías reales generadas para la serie.
