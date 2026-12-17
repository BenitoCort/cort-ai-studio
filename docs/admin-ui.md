# Sistema visual de Cort AI Studio

El Dashboard es la referencia visual. `assets/admin.css` reúne la paleta, los acentos, la tipografía, las escalas de espaciado, los radios, las sombras y los estilos de enfoque bajo `.cort-ai`. El Dashboard usa sus propias cuadrículas y encabezado en `assets/dashboard.css`. Las pantallas secundarias usan la misma base y cargan `assets/admin-modules.css` mediante `Admin::module_styles()`.

## Componentes compartidos

| Componente | Uso |
| --- | --- |
| Encabezado de módulo | `views/module-header.php` recibe título, descripción opcional, icono, acento y enlaces adicionales. Incluye el enlace al Dashboard cuando el usuario tiene acceso. Writer usa violeta, Page Builder usa azul, SEO usa rosa y Settings y Coming Soon usan pizarra. |
| Tarjetas y resultados | `.cort-ai-card` define la superficie, el borde y la sombra. `.cort-ai-card--dark` adapta los colores al panel oscuro. `.cort-ai-stat-card` y `.cort-ai-result-stats` presentan tokens, imágenes y costos. `.cort-ai-inset` agrupa información y controles relacionados. |
| Formularios y acciones | `.cort-ai-field`, `.cort-ai-fields` y `.cort-ai-checks` organizan los controles nativos. `.cort-ai-button` y los botones de WordPress comparten el tratamiento visual dentro de los módulos. `.cort-ai-action-bar` agrupa las acciones principales. |
| Tonos de escritura | `views/writing-tones.php` comparte casillas nativas con estilo de chip entre AI Blog Writer y Settings. La barra espaciadora cambia el tono enfocado y el resumen anuncia el conteo y la voz combinada. |
| Estados y progreso | `.cort-ai-pill` y `.cort-ai-notice` usan `data-tone` para dar color al estado que ya comunica el texto. `.cort-ai-spinner` y `.cort-ai-progress` reflejan el trabajo en curso. El progreso de imágenes presenta el conteo real. Writer y Page Builder muestran progreso indeterminado mientras procesan una solicitud. |
| Listados y paneles | `.cort-ai-table` y `.cort-ai-table-wrap` dan estilo a las tablas. `.cort-ai-disclosure` conserva el control nativo de `details` y `.cort-ai-empty` presenta el contenido de los estados vacíos. |

Cada pantalla secundaria tiene un contenedor `.cort-ai-module`. La hoja compartida adapta sus columnas al espacio disponible y respeta `prefers-reduced-motion`. Los avisos de WordPress usan su ancla `.wp-header-end` fuera de los encabezados oscuros. La tabla de imágenes de SEO se reorganiza en tarjetas cuando su contenedor se estrecha. La vista previa de Elementor conserva el ancho elegido y desplaza solo el área de previsualización cuando hace falta.

Los estilos de `assets/page-builder.css` y `assets/seo-optimizer.css` cubren la estructura y los listados específicos de sus módulos. Los identificadores de formulario y los atributos `data-*` siguen siendo los puntos de conexión con JavaScript. `assets/page-design.css` pertenece al contenido generado para Elementor.
