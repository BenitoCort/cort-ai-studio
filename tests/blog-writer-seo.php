<?php
/** Run with Rank Math or Yoast active on the marked, disposable WordPress installation. */
namespace CortAIStudioTests;

use CortAIStudio\{Article, ArticleSeo, Drafts, Images, Jobs, OpenAI, Settings, Sources, Writer};

if (PHP_SAPI !== 'cli') {
    exit('CLI only.');
}
$root = rtrim((string) getenv('CORT_AI_TEST_WP_ROOT'), '/\\');
$marker = $root . '/.cort-ai-studio-test';
if (!$root || !is_file($marker) || trim(file_get_contents($marker)) !== 'CORT_AI_STUDIO_ISOLATED_TEST') {
    exit("An isolated test installation marker is required.\n");
}
require $root . '/wp-load.php';
if (!defined('CORT_AI_PB_TEST_INSTALLATION') || CORT_AI_PB_TEST_INSTALLATION !== true || wp_get_environment_type() !== 'local') {
    exit("An isolated local WordPress installation is required.\n");
}
require_once ABSPATH . 'wp-admin/includes/post.php';
$admin = get_user_by('login', 'cort_test_admin');
if (!$admin || !user_can($admin, 'manage_options')) {
    exit("The isolated administrator cort_test_admin is required.\n");
}
wp_set_current_user($admin->ID);
$settings = new Settings();
$settings->save_key('sk-cort-ai-isolated-test-key', false);
$config = $settings->read();
$config['budget'] = 25;
$settings->save($config);
$jobs = new Jobs();
$jobs->ready();
$writer = new Writer($settings, $jobs, new OpenAI($settings), new Sources(), new Article(), new Drafts(), new Images());

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new \RuntimeException($message);
    }
}

function usable(mixed $value): mixed
{
    expect(!is_wp_error($value), is_wp_error($value) ? $value->get_error_message() : '');
    return $value;
}

function line(string $text, string $source = '', string $anchor = ''): array
{
    return ['text' => $text, 'links' => $source === '' ? [] : [['source_id' => $source, 'anchor' => $anchor]]];
}

function article(string $language): array
{
    $es = $language === 'es';
    $keyword = $es ? 'medición del cloro' : 'pool water testing';
    $checks = $es
        ? [line('Enjuaga el recipiente con el agua de la piscina.'), line('Toma la muestra lejos de la boquilla.'), line('Anota el resultado y la hora.')]
        : [
            line('Rinse the tube following the CDC guidance before collecting the sample.', 'E1', 'CDC guidance'),
            line('Use the pool operation guide when setting up a weekly record.', 'E2', 'pool operation guide'),
            line('Keep the water quality advice nearby as you record each measurement.', 'E3', 'water quality advice'),
        ];
    $notes = $es ? [
        'Antes de usar el kit, revisa la fecha de los reactivos y busca la ficha de instrucciones. Si hay varios frascos parecidos, ordénalos en el mismo orden que indica la ficha. Así podrás concentrarte en la muestra y leer cada etiqueta con calma mientras haces el procedimiento.',
        'Elige una zona con buena luz para comparar el color con la escala. Evita apoyar la libreta donde pueda mojarse y piensa de antemano cómo vas a registrar una lectura que resulte difícil de distinguir. Anotar esa duda es más útil que adivinar un valor para llenar el espacio.',
        'Usa el mismo formato de registro en cada revisión. Incluye la fecha, el lugar de la toma y cualquier cambio en el equipo. Esos datos dan contexto cuando otra persona revisa las notas. También ayudan a identificar si una diferencia coincide con un cambio en la forma de tomar la muestra.',
        'Al terminar, recoge la superficie de trabajo y guarda los materiales según las indicaciones del fabricante. Deja escrita la fecha de la próxima revisión para que todos sepan cuándo repetir el procedimiento.',
    ] : [
        'Before opening a reagent, check its label and expiration date. Put similar bottles in the order given in the kit instructions so you can compare each label with the steps as you go. That small bit of preparation leaves you free to focus on the sample when you start.',
        'Choose a well-lit place to compare the sample against the color chart. Keep your notebook somewhere it will stay dry. If the color is difficult to distinguish, make a note of what you see so you can discuss the reading or repeat the test according to the kit instructions.',
        'Use a consistent format for every entry. Log the date, sample location, and equipment used. These details are useful when another person reviews the notes or when you want to see whether a change in the results coincided with a change in how the sample was collected.',
        'Put the materials away according to the manufacturer’s instructions after the work is done. Record the date of the next review so anyone who shares the task knows when to repeat it.',
    ];
    return [
        'title' => $es ? 'Medición del cloro en la piscina' : 'Pool water testing at home',
        'slug' => 'isolated-blog-writer-' . $language,
        'seo_title' => $keyword . ($es ? ': 3 pasos definitivos para una rutina más predecible' : ': 3 Effective Steps for a More Predictable Routine'),
        'seo_title_short' => $es ? '' : $keyword . ': 3 Effective Steps',
        'meta_description' => $es ? 'Cómo tomar y registrar una muestra en tres pasos.' : 'Collect and record a pool water sample in three steps.',
        'introduction' => [
            line($es
                ? 'La MEDICIÓN DEL CLORO forma parte de una rutina de cuidado. Prepara una superficie seca junto a la piscina y reserva unos minutos para trabajar sin prisa.'
                : 'POOL WATER TESTING is part of a consistent maintenance routine. Set aside a clean, dry work area and put your test kit where it will be easy to reach.'),
        ],
        'sections' => [[
            'heading' => $es ? 'El momento de tomar la muestra' : 'Pool water testing before a swim',
            'blocks' => [
                ['kind' => 'paragraph', 'lines' => [line($es
                    ? 'Para la medición del cloro, limpia el recipiente según las instrucciones del kit. Ten a mano una libreta y registra cualquier cambio en el aspecto del agua.'
                    : 'Before pool water testing, prepare the sample container according to the kit instructions. Keep a notebook nearby and record any changes in the appearance of the water.')]],
                ['kind' => 'subheading', 'lines' => [line($es ? 'Antes de medir' : 'Set up the work area')]],
                ['kind' => 'subheading_4', 'lines' => [line($es ? 'Registro de la medición del cloro' : 'Recording the result')]],
                ['kind' => 'numbered_list', 'lines' => $checks],
                ['kind' => 'paragraph', 'lines' => array_map(static fn(string $note): array => line($note), $notes)],
                ['kind' => 'paragraph', 'lines' => [
                    $es
                        ? line('Consulta los pasos de operación si necesitas orientar la rutina.', 'E1', 'ancla que falta')
                        : line('Use the operator handbook for any checks that require more detail.', 'E4', 'operator handbook'),
                    line($es ? 'Un aviso sin fuente.' : 'A citation with an unapproved ID.', 'E99', $es ? 'aviso' : 'citation'),
                ]],
            ],
        ]],
        'conclusion' => [line($es
            ? 'Repite el procedimiento cuando corresponda. Una nota fechada permite comparar resultados obtenidos con el mismo método.'
            : 'Repeat the procedure as needed. A dated entry lets you compare measurements taken using the same method.')],
        'call_to_action' => line($es ? 'Prepara el kit y abre un registro para la próxima revisión.' : 'Prepare the kit and start a record for your next check.'),
        'categories' => [],
        'tags' => [],
        'images' => [
            ['slot' => 'featured', 'after_section' => 0, 'title' => 'Poolside kit', 'alt' => 'A sample bottle for pool water testing beside the pool', 'prompt' => 'Wide view of a pool with a sample bottle on the edge.'],
            ['slot' => 'content_1', 'after_section' => 1, 'title' => 'Water sample', 'alt' => $es ? 'Una persona compara una tira con una escala durante la medición del cloro' : 'A technician compares a color strip during pool water testing', 'prompt' => 'Close-up of a hand comparing a pool test strip with a color chart.'],
        ],
    ];
}

const CITATIONS = [
    'https://www.cdc.gov/healthy-swimming/about/index.html?check=1&lang=en' => 'CDC guidance on healthy swimming',
    'https://www.cdc.gov/model-aquatic-health-code/' => 'CDC Model Aquatic Health Code',
    'https://www.epa.gov/waterdata' => 'EPA water quality data',
    'https://www.phta.org/standards-and-codes/' => 'Pool & Hot Tub Alliance standards',
];

$requests = [];
$research_mode = 'success';
add_filter('pre_http_request', static function ($pre, $args, $url) use (&$requests, &$research_mode) {
    if (!str_starts_with($url, 'https://api.openai.com/v1/')) {
        return new \WP_Error('test_network_blocked', 'External networking disabled in the fixture.');
    }
    $payload = json_decode($args['body'], true);
    if (str_ends_with($url, '/images/generations')) {
        $requests[] = ['image', $payload];
        $jpeg = (string) getenv('CORT_AI_TEST_JPEG');
        expect(is_file($jpeg), 'Set CORT_AI_TEST_JPEG to a small disposable JPEG.');
        $response = ['data' => [['b64_json' => base64_encode(file_get_contents($jpeg))]], 'usage' => ['input_tokens' => 10, 'output_tokens' => 20]];
    } else {
        $response = ['id' => 'resp_writer_seo_' . count($requests), 'status' => 'completed', 'usage' => ['input_tokens' => 100, 'output_tokens' => 200], 'output' => []];
        $input = json_decode($payload['input'], true);
        if (!empty($payload['tools'])) {
            $requests[] = ['research', $input];
            if ($research_mode === 'error') {
                return ['response' => ['code' => 500], 'headers' => [], 'body' => '{}'];
            }
            $citations = $research_mode === 'success' ? CITATIONS : ['https://example.test/no-source' => 'Unusable source'];
            $annotation = [];
            foreach ($citations as $link => $title) {
                $annotation[] = ['type' => 'url_citation', 'url' => $link, 'title' => $title];
            }
            $part = ['text' => 'Isolated test research notes.', 'annotations' => $annotation];
            $response['output'][] = ['type' => 'web_search_call'];
        } else {
            $requests[] = ['text', $input];
            expect(str_contains($payload['instructions'], 'one cohesive voice') &&
                str_contains($payload['instructions'], 'additional instructions, then selected_writing_tones'), 'Editorial precedence or tone blending is missing.');
            expect($payload['model'] === Settings::DEFAULT_MODEL && $payload['reasoning'] === ['effort' => 'medium'], 'Text model or reasoning changed.');
            $part = ['text' => wp_json_encode(article($input['brief']['language'] === 'Spanish' ? 'es' : 'en'))];
        }
        $response['output'][] = ['type' => 'message', 'role' => 'assistant', 'content' => [['type' => 'output_text'] + $part]];
    }
    return ['response' => ['code' => 200], 'headers' => [], 'body' => wp_json_encode($response)];
}, 10, 3);

function submit(string $language, array $extra): \WP_REST_Response
{
    global $wpdb, $requests;
    $requests = [];
    $wpdb->query("UPDATE {$wpdb->prefix}cort_ai_studio_jobs SET created_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 SECOND)");
    $request = new \WP_REST_Request('POST', '/cort-ai-studio/v1/jobs');
    $request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
    $request->set_header('Content-Type', 'application/json');
    $request->set_body(wp_json_encode($extra + [
        'request_id' => wp_generate_uuid4(),
        'topic' => 'Testing a swimming pool',
        'keyword' => $language === 'es' ? 'medición del cloro' : 'pool water testing',
        'language' => $language,
        'length' => 'custom',
        'custom_words' => 300,
        'model' => Settings::DEFAULT_MODEL,
        'effort' => 'medium',
        'internal' => false,
    ]));
    return rest_do_request($request);
}

function start(string $language, array $extra = []): array
{
    $response = submit($language, $extra);
    expect($response->get_status() === 200, wp_json_encode($response->get_data()));
    return $response->get_data();
}

function expect_tones(array $expected): void
{
    global $requests;
    $text_requests = array_values(array_filter($requests, static fn(array $request): bool => $request[0] === 'text'));
    expect(count($text_requests) === 1, 'Expected exactly one text-generation request.');
    expect($text_requests[0][1]['brief']['selected_writing_tones'] === $expected, 'Unexpected selected writing tones in the prompt.');
}

function advance(array $job, bool $stop_at_save = false): array
{
    global $writer;
    for ($step = 0; $step < 12 && $job['status'] === 'running'; ++$step) {
        $job = usable($writer->advance($job['id']));
        if ($job['can_skip']) $job = usable($writer->advance($job['id'], 'skip', false, $job['recovery_id']));
        expect($job['pause'] === '', $job['pause']);
        if ($stop_at_save && $job['draft_saved']) {
            return $job;
        }
    }
    expect(in_array($job['status'], ['complete', 'partial'], true) && !empty($job['post']['id']), 'No saved draft: ' . wp_json_encode($job['warnings']));
    return $job;
}

function reopened(array $job): \WP_Post
{
    $id = $job['post']['id'];
    clean_post_cache($id);
    $post = get_post($id);
    expect($post instanceof \WP_Post && $post->post_status === 'draft', 'The generated post must reopen as a draft.');
    return $post;
}

function assert_no_external(array $job, \WP_Post $post): void
{
    expect(!str_contains($post->post_content, '<a ') && $job['usage']['images'] === 0, 'Unexpected citation or image.');
    expect(!get_post_thumbnail_id($post) && !has_block('core/image', $post), 'Images were inserted with images disabled.');
}

if (($argv[1] ?? '') === 'yoast') {
    expect(defined('WPSEO_VERSION') && !Drafts::rank_math_active(), 'Enable Yoast only for this mode.');
    $job = advance(start('en', ['keyword' => '', 'tone' => 'informative']));
    $post = reopened($job);
    expect(get_post_meta($post->ID, '_yoast_wpseo_title', true) === $job['seo']['title'] && $job['seo']['title'] !== '', 'Yoast title was not read from its native field.');
    expect(get_post_meta($post->ID, '_yoast_wpseo_metadesc', true) === article('en')['meta_description'], 'Yoast meta description missing.');
    expect(!metadata_exists('post', $post->ID, 'rank_math_focus_keyword') && $job['keyword_usage'] === null, 'A blank keyword must leave focus metadata and density empty.');
    expect(array_column($requests, 0) === ['text'], 'Disabled web/image stages were called.');
    expect_tones(['Informative']);
    assert_no_external($job, $post);
    echo 'PASS Yoast ', WPSEO_VERSION, ', blank keyword, images and search disabled. Draft ', $post->ID, ".\n";
    exit;
}

expect(Drafts::rank_math_active() && !defined('WPSEO_VERSION'), 'Enable Rank Math only for this mode.');
foreach (['en', 'es'] as $language) {
    $es = $language === 'es';
    $keyword = $es ? 'medición del cloro' : 'pool water testing';
    $tones = $es ? ['formal', 'casual'] : [' Conversational ', 'informative', 'PROFESSIONAL', 'informative'];
    $job = advance(start($language, ['tones' => $tones, 'external' => true, 'featured' => !$es, 'content_images' => true, 'image_count' => 1]));
    $post = reopened($job);
    $id = $post->ID;
    $content = $post->post_content;
    $title = get_post_meta($id, 'rank_math_title', true);
    expect(get_post_meta($id, 'rank_math_focus_keyword', true) === $keyword, 'Rank Math focus keyword differs from the form.');
    expect($title === $job['seo']['title'] && preg_match_all('/./us', $title) <= 50 && str_starts_with($title, $keyword), 'Rank Math title lost the keyword, limit, or persisted value.');
    expect(ArticleSeo::has_power_word($title, $language) && str_contains($title, '3 '), 'Saved title lost the power word or the list count.');
    expect($post->post_title === article($language)['title'], 'The visible title was replaced by the SEO title.');
    expect(ArticleSeo::has_keyword_heading($content, $keyword) && has_block('core/heading', $post), 'The saved H2 lost the focus phrase.');
    expect(str_contains($content, '<h3 ') && str_contains($content, '<h4 '), 'Native H3/H4 hierarchy did not survive the save.');
    expect($job['keyword_usage']['matches'] === ($es ? 4 : 3), 'Unexpected exact phrase count: ' . wp_json_encode($job['keyword_usage']));
    expect(abs($job['keyword_usage']['density'] - 100 * $job['keyword_usage']['matches'] / $job['keyword_usage']['words']) < 0.001 &&
        abs($job['keyword_usage']['density'] - 1) < 0.25, 'Incorrect density for the sample article.');
    $image = array_values(array_filter(parse_blocks($content), static fn(array $block): bool => $block['blockName'] === 'core/image'))[0] ?? [];
    $alt = (string) get_post_meta($image['attrs']['id'] ?? 0, '_wp_attachment_image_alt', true);
    expect(str_contains($alt, $keyword) && str_contains($image['innerHTML'], 'alt="' . esc_attr($alt) . '"'), 'Keyword alt did not persist on the attachment and native block.');
    expect((bool) get_post_thumbnail_id($id) === !$es, 'Image selection was ignored.');
    $links = new \WP_HTML_Tag_Processor($content);
    $count = 0;
    while ($links->next_tag('A')) {
        expect(isset(CITATIONS[$links->get_attribute('href')]), 'A saved anchor points outside the admitted citations.');
        expect($links->get_attribute('rel') === null, 'An editorial link should have normal link behavior.');
        ++$count;
    }
    expect($count === ($es ? 1 : 3) && (!$es || str_contains($content, '>Recursos</h2>')), 'Inline citation limit or resource fallback failed.');
    expect($requests[1][1]['brief']['primary_keyword'] === $keyword && $requests[1][1]['brief']['seo_title_power_words'], 'The prompt missed the keyword or localized power words.');
    expect_tones($es ? ['Formal', 'Casual'] : ['Professional', 'Informative', 'Conversational']);
    expect(array_column($requests, 0) === ($es ? ['research', 'text', 'image'] : ['research', 'text', 'image', 'image']), 'Unexpected provider stages.');
    echo "PASS Rank Math ", RANK_MATH_VERSION, " $language. Draft $id, keyword usage ", wp_json_encode($job['keyword_usage']), ".\n";
}

foreach ([['professional', 'unsupported'], [['friendly']], ['tone' => 'formal'], 8] as $invalid) {
    expect(submit('en', ['tones' => $invalid])->get_status() === 400 && !$requests, 'An invalid tone selection passed REST validation.');
}

try {
    $preferences = $config;
    $preferences['default_writing_tones'] = [];
    $preferences['profile']['brand_voice'] = '';
    $preferences['profile']['editorial_instructions'] = '';
    $settings->save($preferences);
    reopened(advance(start('en', ['tones' => []])));
    expect_tones(['Professional']);

    $preferences['profile']['brand_voice'] = 'Warm and measured.';
    $settings->save($preferences);
    reopened(advance(start('en')));
    expect_tones([]);
    expect($requests[0][1]['website_profile']['brand_voice'] === 'Warm and measured.', 'Free-text brand voice did not reach the prompt.');

    $preferences['default_writing_tones'] = ['technical', 'friendly', 'friendly'];
    $settings->save($preferences);
    $job = start('es', ['tones' => [], 'instructions' => 'Usa explicaciones breves.']);
    $settings->save(array_replace($preferences, ['default_writing_tones' => 'analytical']));
    expect($settings->read()['default_writing_tones'] === ['analytical'], 'A single stored default was not normalized.');
    reopened(advance($job));
    expect_tones(['Friendly', 'Technical']);
    expect($requests[0][1]['brief']['instructions'] === 'Usa explicaciones breves.', 'Additional article instructions were lost.');

    reopened(advance(start('en', ['tones' => ['educational']])));
    expect_tones(['Educational']);
    expect(array_column($requests, 0) === ['text'], 'A single explicit tone triggered another provider call.');
} finally {
    $settings->save($config);
}
echo "PASS Writing tone validation, empty selection, Brand voice, saved defaults, operation snapshot and article override.\n";

$job = advance(start('en', ['featured' => true]));
$post = reopened($job);
$featured = (int) get_post_thumbnail_id($post);
expect($featured > 0 && !has_block('core/image', $post) &&
    str_contains(get_post_meta($featured, '_wp_attachment_image_alt', true), 'pool water testing'), 'Featured-only alt was not saved on the selected attachment.');
echo "PASS Featured image only. Draft {$post->ID}.\n";

$job = advance(start('en', ['seo' => false]));
$post = reopened($job);
assert_no_external($job, $post);
expect(array_column($requests, 0) === ['text'] && $job['seo'] === null &&
    !metadata_exists('post', $post->ID, 'rank_math_title') && !metadata_exists('post', $post->ID, 'rank_math_focus_keyword'), 'SEO or other disabled stages still ran.');
echo "PASS SEO, images and search disabled.\n";

$job = advance(start('en', ['keyword' => "\u{00A0}"]));
$post = reopened($job);
expect(!metadata_exists('post', $post->ID, 'rank_math_focus_keyword') && $job['keyword_usage'] === null &&
    $job['seo']['title'] !== '', 'An empty keyword prevented SEO generation or created a focus keyword.');
echo "PASS Blank keyword with Rank Math active.\n";

$research_mode = 'empty';
$job = advance(start('es', ['external' => true]));
$post = reopened($job);
assert_no_external($job, $post);
expect(($job['diagnostics'][0]['code'] ?? '') === 'research' && $job['diagnostics'][0]['recovery'] === 'skipped', 'Missing research diagnosis on a saved draft.');
echo "PASS Search without usable results.\n";

$research_mode = 'error';
$job = advance(start('en', ['external' => true]));
assert_no_external($job, reopened($job));
expect(($job['diagnostics'][0]['code'] ?? '') === 'server' && $job['diagnostics'][0]['recovery'] === 'skipped' &&
    array_column($requests, 0) === ['research', 'text'], 'Research failure should warn and still save the draft.');
$research_mode = 'success';
echo "PASS Search failure.\n";

$strip_links = static function (array $data): array {
    $data['post_content'] = preg_replace('~</?a\b[^>]*>~i', '', $data['post_content']);
    return $data;
};
add_filter('wp_insert_post_data', $strip_links);
$job = advance(start('en', ['external' => true]));
remove_filter('wp_insert_post_data', $strip_links);
assert_no_external($job, reopened($job));
expect(str_contains(implode(' ', $job['warnings']), 'No verified web citation was found in the saved draft') &&
    array_column($requests, 0) === ['research', 'text'], 'The saved content was not verified or the article was regenerated.');
echo "PASS Save-time link removal detected without another text generation.\n";

$job = advance(start('es', ['content_images' => true, 'image_count' => 1]), true);
$id = $jobs->find($job['id'])['post_id'];
$manual = get_post_field('post_content', $id, 'raw') .
    get_comment_delimited_block_content('core/paragraph', [], '<p><a href="https://www.cdc.gov/" rel="sponsored nofollow">Manual citation</a></p>');
usable(wp_update_post(wp_slash(['ID' => $id, 'post_title' => 'Manual visible title', 'post_content' => $manual]), true));
update_post_meta($id, 'rank_math_title', 'Manual SEO title');
delete_post_meta($id, 'rank_math_focus_keyword');
$job = advance($job);
$post = reopened($job);
expect($post->ID === $id && $post->post_title === 'Manual visible title' && str_contains($post->post_content, 'rel="sponsored nofollow"') &&
    $job['seo']['title'] === 'Manual SEO title' && !metadata_exists('post', $id, 'rank_math_focus_keyword'), 'Resuming changed an editor’s work or created another post.');
echo "PASS Resume retains manual content, SEO metadata and sponsored attributes.\n";

$usage = ArticleSeo::keyword_usage('<h2>MEDICIÓN <strong>DEL CLORO</strong></h2><p>medicion del cloro</p>' .
    '<p>medición del clorofilo.</p><p>medición del</p><p>cloro</p>' .
    '<img alt="medición del cloro"><a href="https://www.cdc.gov/medición-del-cloro">Fuente</a> https://www.cdc.gov/medición-del-cloro', 'medición del cloro');
expect($usage['matches'] === 1 && $usage['words'] === 13, 'Density counted a URL, alt attribute, partial phrase, or an accentless variant.');
echo "PASS Density uses whole, accent-preserving phrases from visible text.\n";
