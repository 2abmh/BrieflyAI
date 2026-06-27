<?php
/**
 * Plugin Name: BrieflyAI
 * Description: Adds a floating BrieflyAI button that creates clear summaries of long webpage content.
 * Version: 1.3.0
 * Author: Abdul Basit
 */

if (!defined('ABSPATH')) {
    exit;
}

class BrieflyAI_Plugin {
    private $option_name = 'psg_settings';
    private $usage_option_name = 'psg_usage_stats';
    private $cache_version = 'v7';
    private $max_content_length = 12000;
    private $summary_lengths = [
        'quick' => [
            'label' => 'Quick',
            'words' => 80,
        ],
        'standard' => [
            'label' => 'Standard',
            'words' => 180,
        ],
        'detailed' => [
            'label' => 'Detailed',
            'words' => 350,
        ],
    ];
    private $summary_modes = [
        'structured' => [
            'label' => 'Custom sections',
            'description' => 'Use the selected summary sections.',
            'instructions' => '',
        ],
        'quick_summary' => [
            'label' => 'Quick summary',
            'description' => 'Short scan-friendly paragraph plus takeaway.',
            'instructions' => "Use a compact quick-summary format. Keep the Overview tight and prioritize only the most useful visitor-facing facts.",
        ],
        'detailed_summary' => [
            'label' => 'Detailed summary',
            'description' => 'More context and explanation.',
            'instructions' => "Use a detailed summary format. Explain context, important details, and implications without padding.",
        ],
        'bullet_points' => [
            'label' => 'Bullet points',
            'description' => 'Mostly bullets for fast scanning.',
            'instructions' => "Use bullet points as the primary output. Keep paragraphs to a minimum.",
        ],
        'faq' => [
            'label' => 'FAQ',
            'description' => 'Questions and answers.',
            'instructions' => "Use an FAQ-style output. Write concise question-and-answer items based only on the provided page.",
        ],
        'key_takeaways' => [
            'label' => 'Key takeaways',
            'description' => 'Decision-focused takeaways.',
            'instructions' => "Focus on key takeaways. Prioritize what a reader should remember or do next.",
        ],
        'social_caption' => [
            'label' => 'Social media caption',
            'description' => 'Short caption for sharing.',
            'instructions' => "Write a concise social media caption. Make it useful and shareable without hashtags unless the page clearly suggests them.",
        ],
    ];

    public function __construct() {
        add_action('admin_menu', [$this, 'add_admin_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_post_brieflyai_reset_usage', [$this, 'handle_reset_usage']);
        add_action('admin_post_brieflyai_preview_summary', [$this, 'handle_admin_preview']);

        add_action('wp_enqueue_scripts', [$this, 'enqueue_assets']);
        add_action('wp_footer', [$this, 'render_ui']);

        add_action('wp_ajax_psg_summarize_page', [$this, 'handle_summary_request']);
        add_action('wp_ajax_nopriv_psg_summarize_page', [$this, 'handle_summary_request']);

        add_shortcode('brieflyai_summary', [$this, 'render_summary_shortcode']);
        add_action('transition_post_status', [$this, 'schedule_summary_generation_on_publish'], 10, 3);
        add_action('brieflyai_generate_post_summary_event', [$this, 'generate_summary_for_post_event']);
        add_action('wp_head', [$this, 'render_seo_meta_tags'], 4);
    }

    public function add_admin_menu() {
        add_menu_page(
            'BrieflyAI Customization',
            'BrieflyAI',
            'manage_options',
            'brieflyai',
            [$this, 'customization_page'],
            'dashicons-text-page',
            58
        );

        add_options_page(
            'BrieflyAI Connection',
            'BrieflyAI Connection',
            'manage_options',
            'brieflyai-api-security',
            [$this, 'api_security_page']
        );
    }

    public function register_settings() {
        register_setting('brieflyai_customization_group', $this->option_name, [$this, 'sanitize_settings']);
        register_setting('brieflyai_api_security_group', $this->option_name, [$this, 'sanitize_settings']);

        add_settings_section(
            'brieflyai_customization_section',
            'Summary Display',
            function () {
                echo '<p>Choose where BrieflyAI appears and how the summary button is presented.</p>';
            },
            'brieflyai-customization'
        );

        add_settings_field(
            'enabled_post_types',
            'Enable On',
            [$this, 'render_post_types_field'],
            'brieflyai-customization',
            'brieflyai_customization_section'
        );

        add_settings_field(
            'button_label',
            'Button Label',
            [$this, 'render_button_label_field'],
            'brieflyai-customization',
            'brieflyai_customization_section'
        );

        add_settings_section(
            'brieflyai_api_section',
            'Summary Connection',
            function () {
                echo '<p>Configure the private provider connection used to generate summaries.</p>';
            },
            'brieflyai-api-security'
        );

        add_settings_field(
            'api_key',
            'Provider Key',
            [$this, 'render_api_key_field'],
            'brieflyai-api-security',
            'brieflyai_api_section'
        );

        add_settings_field(
            'monthly_summary_allowance',
            'Monthly Summary Allowance',
            [$this, 'render_monthly_summary_allowance_field'],
            'brieflyai-api-security',
            'brieflyai_api_section'
        );
    }

    public function sanitize_settings($input) {
        $sanitized = $this->get_settings();
        $input = is_array($input) ? $input : [];

        if (!defined('BRIEFLYAI_API_KEY')) {
            if (!empty($input['remove_api_key'])) {
                $sanitized['api_key'] = '';
            } elseif (!empty($input['api_key'])) {
                $sanitized['api_key'] = sanitize_text_field($input['api_key']);
            }
        }

        if (!defined('BRIEFLYAI_SUMMARY_ALLOWANCE') && isset($input['monthly_summary_allowance'])) {
            $sanitized['monthly_summary_allowance'] = max(0, absint($input['monthly_summary_allowance']));
        }

        if (isset($input['button_label'])) {
            $sanitized['button_label'] = sanitize_text_field($input['button_label']);
        }

        if (isset($input['enabled_post_types_present'])) {
            $allowed_post_types = array_keys($this->get_available_post_type_options());
            $selected = isset($input['enabled_post_types']) && is_array($input['enabled_post_types']) ? $input['enabled_post_types'] : [];
            $sanitized['enabled_post_types'] = array_values(array_intersect($selected, $allowed_post_types));
        }

        if (isset($input['enabled_locations_present'])) {
            $allowed_locations = array_keys($this->get_available_location_options());
            $selected_locations = isset($input['enabled_locations']) && is_array($input['enabled_locations']) ? $input['enabled_locations'] : [];
            $sanitized['enabled_locations'] = array_values(array_intersect($selected_locations, $allowed_locations));
        }

        $allowed_lengths = array_keys($this->summary_lengths);
        if (isset($input['summary_length']) && in_array($input['summary_length'], $allowed_lengths, true)) {
            $sanitized['summary_length'] = $input['summary_length'];
        }

        $allowed_modes = array_keys($this->summary_modes);
        if (isset($input['summary_mode']) && in_array($input['summary_mode'], $allowed_modes, true)) {
            $sanitized['summary_mode'] = $input['summary_mode'];
        }

        $allowed_tones = ['professional', 'concise', 'conversational', 'technical'];
        if (isset($input['tone']) && in_array($input['tone'], $allowed_tones, true)) {
            $sanitized['tone'] = $input['tone'];
        }

        $allowed_audiences = ['general', 'executives', 'clients', 'technical'];
        if (isset($input['audience']) && in_array($input['audience'], $allowed_audiences, true)) {
            $sanitized['audience'] = $input['audience'];
        }

        if (isset($input['summary_sections_present'])) {
            $allowed_sections = array_keys($this->get_available_sections());
            $selected_sections = isset($input['summary_sections']) && is_array($input['summary_sections']) ? $input['summary_sections'] : [];
            $sanitized['summary_sections'] = array_values(array_intersect($selected_sections, $allowed_sections));
            if (empty($sanitized['summary_sections'])) {
                $sanitized['summary_sections'] = ['overview'];
            }
        }

        if (isset($input['custom_instructions'])) {
            $sanitized['custom_instructions'] = mb_substr(sanitize_textarea_field($input['custom_instructions']), 0, 1000);
        }

        foreach (['shortcode_auto_generate', 'seo_meta_description', 'seo_post_excerpt', 'seo_og_description', 'seo_overwrite_existing'] as $boolean_key) {
            if (array_key_exists($boolean_key, $input)) {
                $sanitized[$boolean_key] = !empty($input[$boolean_key]) ? 1 : 0;
            }
        }

        if (isset($input['estimated_cost_per_1k_tokens'])) {
            $sanitized['estimated_cost_per_1k_tokens'] = max(0, (float) $input['estimated_cost_per_1k_tokens']);
        }

        return $sanitized;
    }

    public function get_settings() {
        $defaults = [
            'api_key' => '',
            'model' => 'gemini-2.5-flash-lite',
            'enabled_post_types' => ['page'],
            'enabled_locations' => ['store'],
            'button_label' => 'Summarize',
            'summary_length' => 'quick',
            'summary_mode' => 'structured',
            'tone' => 'professional',
            'audience' => 'general',
            'summary_sections' => array_keys($this->get_available_sections()),
            'custom_instructions' => '',
            'monthly_summary_allowance' => 0,
            'shortcode_auto_generate' => 0,
            'seo_meta_description' => 0,
            'seo_post_excerpt' => 0,
            'seo_og_description' => 0,
            'seo_overwrite_existing' => 0,
            'estimated_cost_per_1k_tokens' => 0,
        ];

        $saved = get_option($this->option_name, []);
        $settings = wp_parse_args($saved, $defaults);

        if (in_array($settings['model'], ['gemini-1.5-flash', 'gemini-1.5-pro', 'gemini-2.0-flash', 'gemini-2.0-flash-lite'], true)) {
            $settings['model'] = 'gemini-2.5-flash-lite';
        }

        return $settings;
    }

    private function get_default_usage_stats() {
        return [
            'period_key' => current_time('Y-m'),
            'period_started_at' => current_time('mysql'),
            'period_api_requests' => 0,
            'period_summaries_generated' => 0,
            'period_failed_requests' => 0,
            'period_cached_results_served' => 0,
            'period_by_length' => array_fill_keys(array_keys($this->summary_lengths), 0),
            'api_requests' => 0,
            'successful_requests' => 0,
            'failed_requests' => 0,
            'cached_results_served' => 0,
            'prompt_tokens' => 0,
            'completion_tokens' => 0,
            'total_tokens' => 0,
            'summaries_generated' => 0,
            'generation_time_total' => 0,
            'period_generation_time_total' => 0,
            'last_request_at' => '',
            'last_success_at' => '',
            'last_failure_at' => '',
            'last_error' => '',
            'by_length' => array_fill_keys(array_keys($this->summary_lengths), 0),
            'by_page' => [],
            'recent_days' => [],
        ];
    }

    private function get_usage_stats() {
        $defaults = $this->get_default_usage_stats();
        $saved = get_option($this->usage_option_name, []);
        $saved = is_array($saved) ? $saved : [];
        $stats = wp_parse_args($saved, $defaults);
        $current_period = current_time('Y-m');
        $period_reset_needed = $stats['period_key'] !== $current_period;

        if ($period_reset_needed) {
            $stats['period_key'] = $current_period;
            $stats['period_started_at'] = current_time('mysql');
            $stats['period_api_requests'] = 0;
            $stats['period_summaries_generated'] = 0;
            $stats['period_failed_requests'] = 0;
            $stats['period_cached_results_served'] = 0;
            $stats['period_generation_time_total'] = 0;
            $stats['period_by_length'] = $defaults['period_by_length'];
        }

        $stats['period_by_length'] = wp_parse_args(
            isset($saved['period_by_length']) && is_array($saved['period_by_length']) && !$period_reset_needed ? $saved['period_by_length'] : [],
            $defaults['period_by_length']
        );
        $stats['by_length'] = wp_parse_args(
            isset($saved['by_length']) && is_array($saved['by_length']) ? $saved['by_length'] : [],
            $defaults['by_length']
        );

        foreach (['period_api_requests', 'period_summaries_generated', 'period_failed_requests', 'period_cached_results_served', 'api_requests', 'successful_requests', 'failed_requests', 'cached_results_served', 'prompt_tokens', 'completion_tokens', 'total_tokens', 'summaries_generated'] as $key) {
            $stats[$key] = absint($stats[$key]);
        }

        foreach (['generation_time_total', 'period_generation_time_total'] as $key) {
            $stats[$key] = isset($stats[$key]) ? max(0, (float) $stats[$key]) : 0;
        }

        foreach ($stats['by_length'] as $key => $value) {
            $stats['by_length'][$key] = absint($value);
        }

        foreach ($stats['period_by_length'] as $key => $value) {
            $stats['period_by_length'][$key] = absint($value);
        }

        foreach (['period_key', 'period_started_at', 'last_request_at', 'last_success_at', 'last_failure_at', 'last_error'] as $key) {
            $stats[$key] = isset($stats[$key]) ? (string) $stats[$key] : '';
        }

        $stats['recent_days'] = $this->normalize_recent_usage_days(
            isset($saved['recent_days']) && is_array($saved['recent_days']) ? $saved['recent_days'] : []
        );
        $stats['by_page'] = $this->normalize_page_usage(
            isset($saved['by_page']) && is_array($saved['by_page']) ? $saved['by_page'] : []
        );

        if ($period_reset_needed) {
            $this->update_usage_stats($stats);
        }

        return $stats;
    }

    private function normalize_recent_usage_days($days) {
        $normalized = [];
        $cutoff = strtotime(current_time('Y-m-d') . ' -30 days');

        foreach ($days as $date => $record) {
            if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                continue;
            }

            if (strtotime($date) < $cutoff || !is_array($record)) {
                continue;
            }

            $normalized[$date] = [
                'summaries' => isset($record['summaries']) ? absint($record['summaries']) : 0,
                'saved_views' => isset($record['saved_views']) ? absint($record['saved_views']) : 0,
                'issues' => isset($record['issues']) ? absint($record['issues']) : 0,
            ];
        }

        ksort($normalized);

        return $normalized;
    }

    private function normalize_page_usage($pages) {
        $normalized = [];

        foreach ($pages as $key => $record) {
            if (!is_array($record)) {
                continue;
            }

            $page_key = is_string($key) ? sanitize_key($key) : '';

            if (empty($page_key)) {
                $page_key = md5((string) ($record['url'] ?? '') . '|' . (string) ($record['title'] ?? ''));
            }

            $normalized[$page_key] = [
                'title' => isset($record['title']) ? mb_substr(sanitize_text_field($record['title']), 0, 120) : 'Untitled',
                'url' => isset($record['url']) ? esc_url_raw($record['url']) : '',
                'count' => isset($record['count']) ? absint($record['count']) : 0,
                'last_generated_at' => isset($record['last_generated_at']) ? sanitize_text_field($record['last_generated_at']) : '',
            ];
        }

        uasort($normalized, function ($a, $b) {
            return $b['count'] <=> $a['count'];
        });

        return array_slice($normalized, 0, 25, true);
    }

    private function add_daily_usage(&$stats, $metric) {
        $today = date('Y-m-d', current_time('timestamp'));
        $stats['recent_days'] = isset($stats['recent_days']) && is_array($stats['recent_days'])
            ? $this->normalize_recent_usage_days($stats['recent_days'])
            : [];

        if (!isset($stats['recent_days'][$today])) {
            $stats['recent_days'][$today] = [
                'summaries' => 0,
                'saved_views' => 0,
                'issues' => 0,
            ];
        }

        if (isset($stats['recent_days'][$today][$metric])) {
            $stats['recent_days'][$today][$metric]++;
        }
    }

    private function update_usage_stats($stats) {
        update_option($this->usage_option_name, $stats, false);
    }

    private function add_page_usage(&$stats, $post_id, $page_url, $page_title) {
        $page_key = $post_id ? 'post_' . absint($post_id) : 'url_' . md5(untrailingslashit($page_url));
        $stats['by_page'] = isset($stats['by_page']) && is_array($stats['by_page'])
            ? $this->normalize_page_usage($stats['by_page'])
            : [];

        if (!isset($stats['by_page'][$page_key])) {
            $stats['by_page'][$page_key] = [
                'title' => $page_title ?: 'Untitled',
                'url' => $page_url,
                'count' => 0,
                'last_generated_at' => '',
            ];
        }

        $stats['by_page'][$page_key]['title'] = $page_title ?: $stats['by_page'][$page_key]['title'];
        $stats['by_page'][$page_key]['url'] = $page_url ?: $stats['by_page'][$page_key]['url'];
        $stats['by_page'][$page_key]['count']++;
        $stats['by_page'][$page_key]['last_generated_at'] = current_time('mysql');
        $stats['by_page'] = $this->normalize_page_usage($stats['by_page']);
    }

    private function get_usage_token_value($usage_metadata, $key) {
        return isset($usage_metadata[$key]) ? absint($usage_metadata[$key]) : 0;
    }

    private function get_summary_provider_error($data, $status_code) {
        $message = '';
        $status = '';

        if (is_array($data) && !empty($data['error']) && is_array($data['error'])) {
            if (!empty($data['error']['message'])) {
                $message = (string) $data['error']['message'];
            }

            if (!empty($data['error']['status'])) {
                $status = (string) $data['error']['status'];
            }
        }

        if (empty($message)) {
            $message = 'The provider did not include a detailed error message.';
        }

        $details = 'HTTP ' . absint($status_code);

        if (!empty($status)) {
            $details .= ' / ' . $status;
        }

        return $details . ': ' . mb_substr(sanitize_text_field($message), 0, 220);
    }

    private function get_client_issue_message($message) {
        $message = is_string($message) ? $message : '';

        if (stripos($message, '503') !== false || stripos($message, 'UNAVAILABLE') !== false || stripos($message, 'overloaded') !== false || stripos($message, 'high demand') !== false) {
            return 'Summary provider was busy. The plugin will retry or use a fallback model automatically.';
        }

        if (stripos($message, '429') !== false || stripos($message, 'RESOURCE_EXHAUSTED') !== false || stripos($message, 'rate limit') !== false) {
            return 'Provider request limit was reached. Try again later or increase the provider allowance.';
        }

        if (stripos($message, '403') !== false || stripos($message, 'PERMISSION_DENIED') !== false || stripos($message, 'API key') !== false || stripos($message, 'key') !== false) {
            return 'Provider connection needs attention.';
        }

        if (empty($message)) {
            return 'None this month';
        }

        return 'Summary service had an issue. Please try again later.';
    }

    private function get_summary_model_candidates($primary_model) {
        $models = [];
        $primary_model = is_string($primary_model) ? trim($primary_model) : '';

        if (!empty($primary_model)) {
            $models[] = $primary_model;
        }

        $models = array_merge($models, [
            'gemini-2.5-flash-lite',
            'gemini-2.5-flash',
            'gemini-flash-latest',
        ]);

        return array_values(array_unique(array_filter($models)));
    }

    private function is_temporary_provider_status($status_code) {
        return in_array((int) $status_code, [500, 503, 504], true);
    }

    private function request_summary_from_model($api_key, $model, $body) {
        $endpoint = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent?key=' . rawurlencode($api_key);

        $response = wp_remote_post($endpoint, [
            'headers' => [
                'Content-Type' => 'application/json',
            ],
            'body' => wp_json_encode($body),
            'timeout' => 35,
        ]);

        if (is_wp_error($response)) {
            return [
                'model' => $model,
                'response' => $response,
                'status_code' => 0,
                'data' => [],
            ];
        }

        $response_body = wp_remote_retrieve_body($response);
        $data = json_decode($response_body, true);

        return [
            'model' => $model,
            'response' => $response,
            'status_code' => wp_remote_retrieve_response_code($response),
            'data' => is_array($data) ? $data : [],
        ];
    }

    private function request_summary_with_fallbacks($api_key, $primary_model, $body) {
        $last_result = null;
        $models = $this->get_summary_model_candidates($primary_model);

        foreach ($models as $index => $model) {
            $result = $this->request_summary_from_model($api_key, $model, $body);
            $last_result = $result;

            if (is_wp_error($result['response'])) {
                if ($index < count($models) - 1) {
                    sleep(1);
                    continue;
                }

                break;
            }

            if ($result['status_code'] >= 200 && $result['status_code'] < 300) {
                return $result;
            }

            if (!$this->is_temporary_provider_status($result['status_code'])) {
                break;
            }

            if ($index < count($models) - 1) {
                sleep(1);
            }
        }

        return $last_result;
    }

    private function record_api_success($requested_length, $usage_metadata = [], $elapsed_seconds = 0, $post_id = 0, $page_url = '', $page_title = '') {
        $stats = $this->get_usage_stats();
        $now = current_time('mysql');
        $prompt_tokens = $this->get_usage_token_value($usage_metadata, 'promptTokenCount');
        $completion_tokens = $this->get_usage_token_value($usage_metadata, 'candidatesTokenCount');
        $total_tokens = $this->get_usage_token_value($usage_metadata, 'totalTokenCount');
        $elapsed_seconds = max(0, (float) $elapsed_seconds);

        if (!$total_tokens && ($prompt_tokens || $completion_tokens)) {
            $total_tokens = $prompt_tokens + $completion_tokens;
        }

        $stats['api_requests']++;
        $stats['period_api_requests']++;
        $stats['successful_requests']++;
        $stats['summaries_generated']++;
        $stats['period_summaries_generated']++;
        $stats['prompt_tokens'] += $prompt_tokens;
        $stats['completion_tokens'] += $completion_tokens;
        $stats['total_tokens'] += $total_tokens;
        $stats['generation_time_total'] += $elapsed_seconds;
        $stats['period_generation_time_total'] += $elapsed_seconds;
        $stats['last_request_at'] = $now;
        $stats['last_success_at'] = $now;
        $stats['last_error'] = '';

        if (isset($stats['by_length'][$requested_length])) {
            $stats['by_length'][$requested_length]++;
        }

        if (isset($stats['period_by_length'][$requested_length])) {
            $stats['period_by_length'][$requested_length]++;
        }

        $this->add_daily_usage($stats, 'summaries');
        $this->add_page_usage($stats, $post_id, $page_url, $page_title);
        $this->update_usage_stats($stats);
    }

    private function record_api_failure($message) {
        $stats = $this->get_usage_stats();
        $now = current_time('mysql');

        $stats['api_requests']++;
        $stats['period_api_requests']++;
        $stats['failed_requests']++;
        $stats['period_failed_requests']++;
        $stats['last_request_at'] = $now;
        $stats['last_failure_at'] = $now;
        $stats['last_error'] = mb_substr(sanitize_text_field($message), 0, 180);

        $this->add_daily_usage($stats, 'issues');
        $this->update_usage_stats($stats);
    }

    private function record_cache_hit() {
        $stats = $this->get_usage_stats();
        $stats['cached_results_served']++;
        $stats['period_cached_results_served']++;
        $this->add_daily_usage($stats, 'saved_views');
        $this->update_usage_stats($stats);
    }

    private function can_generate_new_summary() {
        $allowance = $this->get_monthly_summary_allowance();

        if (!$allowance) {
            return true;
        }

        $stats = $this->get_usage_stats();
        return $stats['period_summaries_generated'] < $allowance;
    }

    public function handle_reset_usage() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to reset BrieflyAI usage.', 'brieflyai'));
        }

        check_admin_referer('brieflyai_reset_usage');
        delete_option($this->usage_option_name);

        wp_safe_redirect(add_query_arg('brieflyai_usage_reset', '1', admin_url('options-general.php?page=brieflyai-api-security')));
        exit;
    }

    private function get_api_key() {
        if (defined('BRIEFLYAI_API_KEY') && is_string(BRIEFLYAI_API_KEY)) {
            return trim(BRIEFLYAI_API_KEY);
        }

        $settings = $this->get_settings();
        return $settings['api_key'];
    }

    private function get_monthly_summary_allowance() {
        if (defined('BRIEFLYAI_SUMMARY_ALLOWANCE')) {
            return max(0, absint(BRIEFLYAI_SUMMARY_ALLOWANCE));
        }

        $settings = $this->get_settings();
        return isset($settings['monthly_summary_allowance']) ? max(0, absint($settings['monthly_summary_allowance'])) : 0;
    }

    public function render_api_key_field() {
        $settings = $this->get_settings();

        if (defined('BRIEFLYAI_API_KEY')) {
            ?>
            <strong>Provider key configured outside WordPress.</strong>
            <p class="description">Remove the external configuration before managing the provider key from this page.</p>
            <?php
            return;
        }

        ?>
        <input
            type="password"
            name="<?php echo esc_attr($this->option_name); ?>[api_key]"
            value=""
            class="regular-text"
            autocomplete="new-password"
            placeholder="<?php echo !empty($settings['api_key']) ? esc_attr('Provider key saved') : esc_attr('Enter provider key'); ?>"
        />
        <p class="description">The saved key is never displayed. Leave this field blank to keep the current key.</p>
        <?php if (!empty($settings['api_key'])) : ?>
            <label>
                <input type="checkbox" name="<?php echo esc_attr($this->option_name); ?>[remove_api_key]" value="1" />
                Remove saved provider key
            </label>
        <?php endif; ?>
        <?php
    }

    public function render_monthly_summary_allowance_field() {
        $allowance = $this->get_monthly_summary_allowance();

        if (defined('BRIEFLYAI_SUMMARY_ALLOWANCE')) {
            ?>
            <strong><?php echo esc_html(number_format_i18n($allowance)); ?> summaries per month</strong>
            <p class="description">This allowance is locked by <code>BRIEFLYAI_SUMMARY_ALLOWANCE</code>.</p>
            <?php
            return;
        }

        ?>
        <input
            type="number"
            min="0"
            step="1"
            name="<?php echo esc_attr($this->option_name); ?>[monthly_summary_allowance]"
            value="<?php echo esc_attr($allowance); ?>"
            class="small-text"
        />
        <p class="description">Set how many new summaries this website can generate each month. Use 0 for unlimited.</p>
        <?php
    }

    public function render_post_types_field() {
        $settings = $this->get_settings();
        $selected = $settings['enabled_post_types'];
        $post_types = $this->get_available_post_type_options();
        ?>
        <input type="hidden" name="<?php echo esc_attr($this->option_name); ?>[enabled_post_types_present]" value="1" />
        <?php foreach ($post_types as $post_type => $label) : ?>
            <label>
                <input type="checkbox" name="<?php echo esc_attr($this->option_name); ?>[enabled_post_types][]" value="<?php echo esc_attr($post_type); ?>" <?php checked(in_array($post_type, $selected, true)); ?> />
                <?php echo esc_html($label); ?>
            </label>
            <br>
        <?php endforeach; ?>
        <?php
    }

    public function render_button_label_field() {
        $settings = $this->get_settings();
        ?>
        <input type="text" name="<?php echo esc_attr($this->option_name); ?>[button_label]" value="<?php echo esc_attr($settings['button_label']); ?>" class="regular-text" />
        <?php
    }

    public function customization_page() {
        $settings = $this->get_settings();
        $sections = $this->get_available_sections();
        $summary_modes = $this->get_summary_modes();
        $usage = $this->get_usage_stats();
        $last_request = !empty($usage['last_request_at'])
            ? date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($usage['last_request_at']))
            : 'Not used yet';
        $summary_allowance = $this->get_monthly_summary_allowance();
        $used_this_month = $usage['period_summaries_generated'];
        $remaining_summaries = $summary_allowance ? max(0, $summary_allowance - $used_this_month) : null;
        $usage_percent = $summary_allowance ? min(100, round(($used_this_month / $summary_allowance) * 100)) : 0;
        $period_label = date_i18n('F Y', strtotime($usage['period_key'] . '-01'));
        $current_timestamp = current_time('timestamp');
        $next_reset_timestamp = strtotime('first day of next month 00:00:00', $current_timestamp);
        $days_until_reset = max(0, (int) ceil(($next_reset_timestamp - $current_timestamp) / DAY_IN_SECONDS));
        $days_elapsed = max(1, (int) date_i18n('j', $current_timestamp));
        $days_in_month = max(1, (int) date_i18n('t', $current_timestamp));
        $average_daily_summaries = $used_this_month / $days_elapsed;
        $projected_monthly_summaries = (int) round($average_daily_summaries * $days_in_month);
        $summary_attempts_this_month = $used_this_month + $usage['period_failed_requests'];
        $success_rate = $summary_attempts_this_month ? round(($used_this_month / $summary_attempts_this_month) * 100) : 100;
        $client_activity_this_month = $used_this_month + $usage['period_cached_results_served'];
        $saved_reuse_rate = $client_activity_this_month ? round(($usage['period_cached_results_served'] / $client_activity_this_month) * 100) : 0;
        $average_generation_time = $usage['summaries_generated'] ? $usage['generation_time_total'] / $usage['summaries_generated'] : 0;
        $period_average_generation_time = $usage['period_summaries_generated'] ? $usage['period_generation_time_total'] / $usage['period_summaries_generated'] : 0;
        $estimated_cost = !empty($settings['estimated_cost_per_1k_tokens']) && !empty($usage['total_tokens'])
            ? ($usage['total_tokens'] / 1000) * (float) $settings['estimated_cost_per_1k_tokens']
            : 0;
        $allowance_status = !$summary_allowance
            ? 'Unlimited plan'
            : ($remaining_summaries > 0 ? 'Active' : 'Limit reached');
        $recent_days = [];
        $max_daily_activity = 1;
        $preview_post_id = isset($_GET['brieflyai_preview_post_id']) ? absint($_GET['brieflyai_preview_post_id']) : 0;
        $preview_summary = $preview_post_id ? $this->get_current_saved_post_summary($preview_post_id) : null;
        $preview_posts = get_posts([
            'post_type' => array_keys($this->get_available_post_type_options()),
            'post_status' => 'publish',
            'numberposts' => 25,
            'orderby' => 'date',
            'order' => 'DESC',
        ]);

        for ($i = 13; $i >= 0; $i--) {
            $day_timestamp = strtotime('-' . $i . ' days', $current_timestamp);
            $day_key = date('Y-m-d', $day_timestamp);
            $day_record = isset($usage['recent_days'][$day_key]) ? $usage['recent_days'][$day_key] : [
                'summaries' => 0,
                'saved_views' => 0,
                'issues' => 0,
            ];
            $day_total = $day_record['summaries'] + $day_record['saved_views'] + $day_record['issues'];
            $max_daily_activity = max($max_daily_activity, $day_total);
            $recent_days[] = [
                'label' => date_i18n('M j', $day_timestamp),
                'summaries' => $day_record['summaries'],
                'saved_views' => $day_record['saved_views'],
                'issues' => $day_record['issues'],
                'total' => $day_total,
            ];
        }
        ?>
        <style>
            .brieflyai-admin { max-width: 1100px; }
            .brieflyai-admin-header { margin: 24px 0; }
            .brieflyai-admin-hero { padding: 28px; border-radius: 18px; color: #fff; background: linear-gradient(135deg, #047f72, #43a957); }
            .brieflyai-admin-title { margin: 0 0 8px; color: #fff; font-size: 30px; line-height: 1.2; font-weight: 400; }
            .brieflyai-admin-hero p { margin: 0; font-size: 15px; opacity: .9; }
            .brieflyai-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 18px; }
            .brieflyai-card { padding: 22px; border: 1px solid #dce5e2; border-radius: 16px; background: #fff; box-shadow: 0 8px 24px rgba(15, 23, 42, .05); }
            .brieflyai-card-wide { grid-column: 1 / -1; }
            .brieflyai-card h2 { margin: 0 0 5px; font-size: 18px; }
            .brieflyai-card > p { margin: 0 0 18px; color: #64748b; }
            .brieflyai-field { display: flex; flex-direction: column; gap: 7px; margin-top: 16px; }
            .brieflyai-field label, .brieflyai-field legend { font-weight: 600; color: #1e293b; }
            .brieflyai-field select, .brieflyai-field input[type="text"], .brieflyai-field input[type="number"], .brieflyai-field textarea { width: 100%; max-width: none; border-color: #cbd5e1; border-radius: 8px; }
            .brieflyai-checks { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
            .brieflyai-check { padding: 11px 12px; border: 1px solid #dce5e2; border-radius: 10px; background: #f8faf9; }
            .brieflyai-stats { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 12px; margin-top: 18px; }
            .brieflyai-stat { padding: 16px; border: 1px solid #dce5e2; border-radius: 12px; background: #f8faf9; }
            .brieflyai-stat strong { display: block; color: #0f172a; font-size: 24px; line-height: 1.1; }
            .brieflyai-stat span { display: block; margin-top: 5px; color: #64748b; font-size: 12px; font-weight: 600; text-transform: uppercase; letter-spacing: .04em; }
            .brieflyai-usage-bar { height: 10px; margin-top: 18px; overflow: hidden; border-radius: 999px; background: #e2e8f0; }
            .brieflyai-usage-bar span { display: block; height: 100%; border-radius: inherit; background: linear-gradient(135deg, #047f72, #43a957); }
            .brieflyai-usage-meta { display: flex; align-items: center; justify-content: space-between; gap: 16px; margin-top: 16px; padding-top: 16px; border-top: 1px solid #e2e8f0; }
            .brieflyai-usage-meta p { margin: 0; color: #64748b; }
            .brieflyai-usage-meta strong { color: #1e293b; }
            .brieflyai-detail-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; margin-top: 18px; }
            .brieflyai-detail-panel { padding: 16px; border: 1px solid #dce5e2; border-radius: 12px; background: #fff; }
            .brieflyai-detail-panel h3 { margin: 0 0 12px; color: #0f172a; font-size: 15px; }
            .brieflyai-detail-list { display: grid; gap: 10px; margin: 0; }
            .brieflyai-detail-list div { display: flex; justify-content: space-between; gap: 12px; color: #64748b; }
            .brieflyai-detail-list dt, .brieflyai-detail-list dd { margin: 0; }
            .brieflyai-detail-list dd { color: #0f172a; font-weight: 700; text-align: right; }
            .brieflyai-bar-row { display: grid; grid-template-columns: 110px 1fr 56px; gap: 10px; align-items: center; margin-top: 10px; color: #475569; }
            .brieflyai-small-bar { height: 8px; overflow: hidden; border-radius: 999px; background: #e2e8f0; }
            .brieflyai-small-bar span { display: block; height: 100%; border-radius: inherit; background: #02907d; }
            .brieflyai-activity-row { display: grid; grid-template-columns: 58px 1fr 120px; gap: 10px; align-items: center; margin-top: 9px; color: #475569; font-size: 12px; }
            .brieflyai-activity-counts { text-align: right; color: #64748b; }
            .brieflyai-activity-counts strong { color: #0f172a; }
            .brieflyai-save { display: flex; align-items: center; justify-content: space-between; margin-top: 18px; padding: 18px 22px; border-radius: 14px; background: #fff; border: 1px solid #dce5e2; }
            .brieflyai-save p { margin: 0; color: #64748b; }
            .brieflyai-preview-card { margin-top: 18px; }
            .brieflyai-preview-output { margin-top: 18px; padding: 16px; border: 1px solid #dce5e2; border-radius: 12px; background: #f8faf9; }
            .brieflyai-preview-output h3 { margin-top: 0; }
            @media (max-width: 900px) { .brieflyai-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
            @media (max-width: 782px) { .brieflyai-grid, .brieflyai-detail-grid { grid-template-columns: 1fr; } .brieflyai-card-wide { grid-column: auto; } .brieflyai-usage-meta, .brieflyai-save { align-items: flex-start; flex-direction: column; } }
            @media (max-width: 520px) { .brieflyai-stats { grid-template-columns: 1fr; } }
        </style>
        <div class="wrap brieflyai-admin">
            <h1 class="screen-reader-text">Customize BrieflyAI</h1>
            <?php settings_errors(); ?>
            <?php if (!empty($_GET['brieflyai_usage_reset'])) : ?>
                <div class="notice notice-success is-dismissible"><p>BrieflyAI usage stats were reset.</p></div>
            <?php endif; ?>
            <?php if (!empty($_GET['brieflyai_preview_done'])) : ?>
                <div class="notice notice-success is-dismissible"><p>BrieflyAI preview loaded from <?php echo esc_html($_GET['brieflyai_preview_done'] === 'cached' ? 'the saved cache' : 'a new generated summary'); ?>.</p></div>
            <?php endif; ?>
            <?php if (!empty($_GET['brieflyai_preview_error'])) : ?>
                <div class="notice notice-error is-dismissible"><p><?php echo esc_html(wp_unslash($_GET['brieflyai_preview_error'])); ?></p></div>
            <?php endif; ?>
            <div class="brieflyai-admin-header">
                <div class="brieflyai-admin-hero">
                    <div class="brieflyai-admin-title">Customize BrieflyAI</div>
                    <p>Control how summaries are written, structured, and shown to visitors.</p>
                </div>
            </div>
            <form method="post" action="options.php">
                <?php settings_fields('brieflyai_customization_group'); ?>
                <div class="brieflyai-grid">
                    <section class="brieflyai-card brieflyai-card-wide">
                        <h2>Summary Usage</h2>
                        <p>Shows how many new summaries this website has used in <?php echo esc_html($period_label); ?>.</p>
                        <div class="brieflyai-stats">
                            <div class="brieflyai-stat">
                                <strong><?php echo esc_html(number_format_i18n($used_this_month)); ?></strong>
                                <span>Used this month</span>
                            </div>
                            <div class="brieflyai-stat">
                                <strong><?php echo esc_html($summary_allowance ? number_format_i18n($remaining_summaries) : 'No limit'); ?></strong>
                                <span>Remaining</span>
                            </div>
                            <div class="brieflyai-stat">
                                <strong><?php echo esc_html($summary_allowance ? number_format_i18n($summary_allowance) : 'Unlimited'); ?></strong>
                                <span>Monthly allowance</span>
                            </div>
                            <div class="brieflyai-stat">
                                <strong><?php echo esc_html(number_format_i18n($usage['period_cached_results_served'])); ?></strong>
                                <span>Saved summary views</span>
                            </div>
                        </div>
                        <div class="brieflyai-usage-bar" aria-hidden="true">
                            <span style="width: <?php echo esc_attr($usage_percent); ?>%;"></span>
                        </div>
                        <div class="brieflyai-stats">
                            <div class="brieflyai-stat">
                                <strong><?php echo esc_html(number_format_i18n($usage['summaries_generated'])); ?></strong>
                                <span>All-time summaries</span>
                            </div>
                            <div class="brieflyai-stat">
                                <strong><?php echo esc_html(number_format_i18n($usage['cached_results_served'])); ?></strong>
                                <span>All-time saved views</span>
                            </div>
                            <div class="brieflyai-stat">
                                <strong><?php echo esc_html(number_format_i18n($usage['period_failed_requests'])); ?></strong>
                                <span>Issues this month</span>
                            </div>
                            <div class="brieflyai-stat">
                                <strong><?php echo esc_html($last_request); ?></strong>
                                <span>Last activity</span>
                            </div>
                        </div>
                        <div class="brieflyai-stats">
                            <div class="brieflyai-stat">
                                <strong><?php echo esc_html(number_format_i18n($average_generation_time, 1)); ?>s</strong>
                                <span>Avg generation time</span>
                            </div>
                            <div class="brieflyai-stat">
                                <strong><?php echo esc_html(number_format_i18n($period_average_generation_time, 1)); ?>s</strong>
                                <span>Avg this month</span>
                            </div>
                            <div class="brieflyai-stat">
                                <strong><?php echo esc_html(number_format_i18n($usage['total_tokens'])); ?></strong>
                                <span>Tracked tokens</span>
                            </div>
                            <div class="brieflyai-stat">
                                <strong><?php echo $estimated_cost ? esc_html('$' . number_format_i18n($estimated_cost, 4)) : esc_html('Set rate'); ?></strong>
                                <span>Estimated API cost</span>
                            </div>
                        </div>
                        <div class="brieflyai-detail-grid">
                            <div class="brieflyai-detail-panel">
                                <h3>Package Details</h3>
                                <dl class="brieflyai-detail-list">
                                    <div>
                                        <dt>Status</dt>
                                        <dd><?php echo esc_html($allowance_status); ?></dd>
                                    </div>
                                    <div>
                                        <dt>Used</dt>
                                        <dd><?php echo esc_html($summary_allowance ? $usage_percent . '%' : 'No limit'); ?></dd>
                                    </div>
                                    <div>
                                        <dt>Resets in</dt>
                                        <dd><?php echo esc_html(number_format_i18n($days_until_reset)); ?> days</dd>
                                    </div>
                                    <div>
                                        <dt>Average per day</dt>
                                        <dd><?php echo esc_html(number_format_i18n($average_daily_summaries, 1)); ?></dd>
                                    </div>
                                    <div>
                                        <dt>Projected month end</dt>
                                        <dd><?php echo esc_html(number_format_i18n($projected_monthly_summaries)); ?></dd>
                                    </div>
                                </dl>
                            </div>

                            <div class="brieflyai-detail-panel">
                                <h3>Service Health</h3>
                                <dl class="brieflyai-detail-list">
                                    <div>
                                        <dt>Successful summaries</dt>
                                        <dd><?php echo esc_html(number_format_i18n($used_this_month)); ?></dd>
                                    </div>
                                    <div>
                                        <dt>Success rate</dt>
                                        <dd><?php echo esc_html(number_format_i18n($success_rate)); ?>%</dd>
                                    </div>
                                    <div>
                                        <dt>Saved summary reuse</dt>
                                        <dd><?php echo esc_html(number_format_i18n($saved_reuse_rate)); ?>%</dd>
                                    </div>
                                    <div>
                                        <dt>Issues this month</dt>
                                        <dd><?php echo esc_html(number_format_i18n($usage['period_failed_requests'])); ?></dd>
                                    </div>
                                    <div>
                                        <dt>Last issue</dt>
                                        <dd><?php echo esc_html($usage['period_failed_requests'] ? $this->get_client_issue_message($usage['last_error']) : 'None this month'); ?></dd>
                                    </div>
                                </dl>
                            </div>

                            <div class="brieflyai-detail-panel">
                                <h3>Summary Types This Month</h3>
                                <?php foreach ($this->summary_lengths as $key => $length) : ?>
                                    <?php
                                    $length_count = isset($usage['period_by_length'][$key]) ? $usage['period_by_length'][$key] : 0;
                                    $length_percent = $used_this_month ? min(100, round(($length_count / $used_this_month) * 100)) : 0;
                                    ?>
                                    <div class="brieflyai-bar-row">
                                        <span><?php echo esc_html($length['label']); ?></span>
                                        <div class="brieflyai-small-bar" aria-hidden="true"><span style="width: <?php echo esc_attr($length_percent); ?>%;"></span></div>
                                        <strong><?php echo esc_html(number_format_i18n($length_count)); ?></strong>
                                    </div>
                                <?php endforeach; ?>
                            </div>

                            <div class="brieflyai-detail-panel">
                                <h3>Recent Activity</h3>
                                <?php foreach ($recent_days as $day) : ?>
                                    <?php $day_percent = min(100, round(($day['total'] / $max_daily_activity) * 100)); ?>
                                    <div class="brieflyai-activity-row">
                                        <span><?php echo esc_html($day['label']); ?></span>
                                        <div class="brieflyai-small-bar" aria-hidden="true"><span style="width: <?php echo esc_attr($day_percent); ?>%;"></span></div>
                                        <span class="brieflyai-activity-counts">
                                            <strong><?php echo esc_html(number_format_i18n($day['summaries'])); ?></strong> new /
                                            <?php echo esc_html(number_format_i18n($day['saved_views'])); ?> saved
                                            <?php if ($day['issues']) : ?>
                                                / <?php echo esc_html(number_format_i18n($day['issues'])); ?> issues
                                            <?php endif; ?>
                                        </span>
                                    </div>
                                <?php endforeach; ?>
                            </div>

                            <div class="brieflyai-detail-panel brieflyai-card-wide">
                                <h3>Most Summarized Pages</h3>
                                <?php if (!empty($usage['by_page'])) : ?>
                                    <dl class="brieflyai-detail-list">
                                        <?php foreach (array_slice($usage['by_page'], 0, 5) as $page) : ?>
                                            <div>
                                                <dt><?php echo esc_html($page['title']); ?></dt>
                                                <dd><?php echo esc_html(number_format_i18n($page['count'])); ?></dd>
                                            </div>
                                        <?php endforeach; ?>
                                    </dl>
                                <?php else : ?>
                                    <p>No generated summaries tracked yet.</p>
                                <?php endif; ?>
                            </div>
                        </div>
                    </section>

                    <section class="brieflyai-card">
                        <h2>Summary Style</h2>
                        <p>Set the default reading experience.</p>
                        <div class="brieflyai-field">
                            <label for="brieflyai-summary-length">Length</label>
                            <select id="brieflyai-summary-length" name="<?php echo esc_attr($this->option_name); ?>[summary_length]">
                                <?php foreach ($this->summary_lengths as $key => $length) : ?>
                                    <option value="<?php echo esc_attr($key); ?>" <?php selected($settings['summary_length'], $key); ?>><?php echo esc_html($length['label'] . ' - about ' . $length['words'] . ' words'); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="brieflyai-field">
                            <label for="brieflyai-summary-mode">Output mode</label>
                            <select id="brieflyai-summary-mode" name="<?php echo esc_attr($this->option_name); ?>[summary_mode]">
                                <?php foreach ($summary_modes as $key => $mode) : ?>
                                    <option value="<?php echo esc_attr($key); ?>" <?php selected($settings['summary_mode'], $key); ?>><?php echo esc_html($mode['label'] . ' - ' . $mode['description']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="brieflyai-field">
                            <label for="brieflyai-tone">Tone</label>
                            <select id="brieflyai-tone" name="<?php echo esc_attr($this->option_name); ?>[tone]">
                                <?php foreach (['professional' => 'Professional', 'concise' => 'Concise', 'conversational' => 'Conversational', 'technical' => 'Technical'] as $key => $label) : ?>
                                    <option value="<?php echo esc_attr($key); ?>" <?php selected($settings['tone'], $key); ?>><?php echo esc_html($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="brieflyai-field">
                            <label for="brieflyai-audience">Audience</label>
                            <select id="brieflyai-audience" name="<?php echo esc_attr($this->option_name); ?>[audience]">
                                <?php foreach (['general' => 'General readers', 'executives' => 'Executives', 'clients' => 'Clients', 'technical' => 'Technical readers'] as $key => $label) : ?>
                                    <option value="<?php echo esc_attr($key); ?>" <?php selected($settings['audience'], $key); ?>><?php echo esc_html($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </section>

                    <section class="brieflyai-card">
                        <h2>Display</h2>
                        <p>Choose where BrieflyAI appears.</p>
                        <div class="brieflyai-field">
                            <label for="brieflyai-button-label">Button label</label>
                            <input id="brieflyai-button-label" type="text" name="<?php echo esc_attr($this->option_name); ?>[button_label]" value="<?php echo esc_attr($settings['button_label']); ?>" />
                        </div>
                        <input type="hidden" name="<?php echo esc_attr($this->option_name); ?>[enabled_post_types_present]" value="1" />
                        <input type="hidden" name="<?php echo esc_attr($this->option_name); ?>[enabled_locations_present]" value="1" />
                        <fieldset class="brieflyai-field">
                            <legend>Enable on</legend>
                            <div class="brieflyai-checks">
                                <?php foreach ($this->get_available_post_type_options() as $post_type => $label) : ?>
                                    <label class="brieflyai-check"><input type="checkbox" name="<?php echo esc_attr($this->option_name); ?>[enabled_post_types][]" value="<?php echo esc_attr($post_type); ?>" <?php checked(in_array($post_type, $settings['enabled_post_types'], true)); ?> /> <?php echo esc_html($label); ?></label>
                                <?php endforeach; ?>
                                <?php foreach ($this->get_available_location_options() as $location => $label) : ?>
                                    <label class="brieflyai-check"><input type="checkbox" name="<?php echo esc_attr($this->option_name); ?>[enabled_locations][]" value="<?php echo esc_attr($location); ?>" <?php checked(in_array($location, $settings['enabled_locations'], true)); ?> /> <?php echo esc_html($label); ?></label>
                                <?php endforeach; ?>
                            </div>
                        </fieldset>
                    </section>

                    <section class="brieflyai-card">
                        <h2>Shortcode</h2>
                        <p>Use <code>[brieflyai_summary]</code> inside a post or page to show its saved summary.</p>
                        <input type="hidden" name="<?php echo esc_attr($this->option_name); ?>[shortcode_auto_generate]" value="0" />
                        <label class="brieflyai-check">
                            <input type="checkbox" name="<?php echo esc_attr($this->option_name); ?>[shortcode_auto_generate]" value="1" <?php checked(!empty($settings['shortcode_auto_generate'])); ?> />
                            Generate a missing shortcode summary on page load
                        </label>
                    </section>

                    <section class="brieflyai-card">
                        <h2>SEO Helper</h2>
                        <p>Optionally reuse the saved summary for SEO text. Existing fields are preserved unless overwrite is enabled.</p>
                        <?php foreach (['seo_meta_description', 'seo_post_excerpt', 'seo_og_description', 'seo_overwrite_existing'] as $seo_key) : ?>
                            <input type="hidden" name="<?php echo esc_attr($this->option_name); ?>[<?php echo esc_attr($seo_key); ?>]" value="0" />
                        <?php endforeach; ?>
                        <div class="brieflyai-checks">
                            <label class="brieflyai-check"><input type="checkbox" name="<?php echo esc_attr($this->option_name); ?>[seo_meta_description]" value="1" <?php checked(!empty($settings['seo_meta_description'])); ?> /> Generate meta description</label>
                            <label class="brieflyai-check"><input type="checkbox" name="<?php echo esc_attr($this->option_name); ?>[seo_post_excerpt]" value="1" <?php checked(!empty($settings['seo_post_excerpt'])); ?> /> Fill post excerpt</label>
                            <label class="brieflyai-check"><input type="checkbox" name="<?php echo esc_attr($this->option_name); ?>[seo_og_description]" value="1" <?php checked(!empty($settings['seo_og_description'])); ?> /> Generate Open Graph description</label>
                            <label class="brieflyai-check"><input type="checkbox" name="<?php echo esc_attr($this->option_name); ?>[seo_overwrite_existing]" value="1" <?php checked(!empty($settings['seo_overwrite_existing'])); ?> /> Overwrite existing BrieflyAI SEO/excerpt fields</label>
                        </div>
                        <div class="brieflyai-field">
                            <label for="brieflyai-cost-rate">Estimated cost per 1,000 tokens</label>
                            <input id="brieflyai-cost-rate" type="number" min="0" step="0.0001" name="<?php echo esc_attr($this->option_name); ?>[estimated_cost_per_1k_tokens]" value="<?php echo esc_attr($settings['estimated_cost_per_1k_tokens']); ?>" />
                        </div>
                    </section>

                    <section class="brieflyai-card brieflyai-card-wide">
                        <h2>Summary Sections</h2>
                        <p>Select the information every generated brief should include.</p>
                        <input type="hidden" name="<?php echo esc_attr($this->option_name); ?>[summary_sections_present]" value="1" />
                        <div class="brieflyai-checks">
                            <?php foreach ($sections as $key => $section) : ?>
                                <label class="brieflyai-check"><input type="checkbox" name="<?php echo esc_attr($this->option_name); ?>[summary_sections][]" value="<?php echo esc_attr($key); ?>" <?php checked(in_array($key, $settings['summary_sections'], true)); ?> /> <?php echo esc_html($section['label']); ?></label>
                            <?php endforeach; ?>
                        </div>
                    </section>

                    <section class="brieflyai-card brieflyai-card-wide">
                        <h2>Custom Instructions</h2>
                        <p>Add business context, preferred terminology, or information the AI should prioritize.</p>
                        <div class="brieflyai-field">
                            <label for="brieflyai-custom-instructions">Instructions</label>
                            <textarea id="brieflyai-custom-instructions" rows="4" maxlength="1000" name="<?php echo esc_attr($this->option_name); ?>[custom_instructions]" placeholder="Example: Prioritize customer impact and clearly explain any risks."><?php echo esc_textarea($settings['custom_instructions']); ?></textarea>
                        </div>
                    </section>
                </div>
                <div class="brieflyai-save">
                    <p>New preferences apply the next time a summary is generated.</p>
                    <?php submit_button('Save Customization', 'primary', 'submit', false); ?>
                </div>
            </form>
            <section class="brieflyai-card brieflyai-card-wide brieflyai-preview-card">
                <h2>Admin Preview</h2>
                <p>Generate or view a sample summary for a published post/page using the current saved settings.</p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('brieflyai_preview_summary'); ?>
                    <input type="hidden" name="action" value="brieflyai_preview_summary" />
                    <div class="brieflyai-field">
                        <label for="brieflyai-preview-post">Post or page</label>
                        <select id="brieflyai-preview-post" name="brieflyai_preview_post_id">
                            <option value="">Select content</option>
                            <?php foreach ($preview_posts as $preview_post) : ?>
                                <?php $preview_post_type = get_post_type_object($preview_post->post_type); ?>
                                <option value="<?php echo esc_attr($preview_post->ID); ?>" <?php selected($preview_post_id, $preview_post->ID); ?>>
                                    <?php echo esc_html(get_the_title($preview_post) . ' (' . ($preview_post_type ? $preview_post_type->labels->singular_name : $preview_post->post_type) . ')'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <p>
                        <?php submit_button('View / Generate Preview', 'secondary', 'submit', false); ?>
                        <label style="margin-left: 12px;"><input type="checkbox" name="brieflyai_preview_refresh" value="1" /> Regenerate instead of using cache</label>
                    </p>
                </form>
                <?php if ($preview_summary) : ?>
                    <div class="brieflyai-preview-output">
                        <h3>Saved Summary Preview</h3>
                        <?php echo wp_kses_post(wpautop(esc_html($preview_summary['summary']))); ?>
                    </div>
                <?php elseif ($preview_post_id) : ?>
                    <p>No saved preview is available for the current content/settings yet.</p>
                <?php endif; ?>
            </section>
        </div>
        <?php
    }

    public function api_security_page() {
        $reset_usage_url = wp_nonce_url(
            admin_url('admin-post.php?action=brieflyai_reset_usage'),
            'brieflyai_reset_usage'
        );
        ?>
        <div class="wrap">
            <h1>BrieflyAI Connection</h1>
            <?php if (!empty($_GET['brieflyai_usage_reset'])) : ?>
                <div class="notice notice-success is-dismissible"><p>BrieflyAI usage stats were reset.</p></div>
            <?php endif; ?>
            <p>Manage the private summary connection and monthly summary allowance.</p>
            <form method="post" action="options.php">
                <?php
                settings_fields('brieflyai_api_security_group');
                do_settings_sections('brieflyai-api-security');
                submit_button('Save Connection Settings');
                ?>
            </form>
            <hr>
            <h2>Usage Maintenance</h2>
            <p>Reset the stored summary usage counters only when starting a new client package manually or after testing.</p>
            <p><a class="button button-secondary" href="<?php echo esc_url($reset_usage_url); ?>">Reset Summary Usage</a></p>
        </div>
        <?php
    }

    public function should_load_on_current_page() {
        if (is_admin()) {
            return false;
        }

        $settings = $this->get_settings();
        $enabled_locations = isset($settings['enabled_locations']) && is_array($settings['enabled_locations']) ? $settings['enabled_locations'] : [];

        if (in_array('home', $enabled_locations, true) && is_front_page()) {
            return true;
        }

        if (in_array('blog', $enabled_locations, true) && is_home()) {
            return true;
        }

        if (is_singular()) {
            $enabled_post_types = $settings['enabled_post_types'];
            $post_type = get_post_type();

            return in_array($post_type, $enabled_post_types, true);
        }

        if (in_array('archives', $enabled_locations, true) && is_archive()) {
            return true;
        }

        if (in_array('search', $enabled_locations, true) && is_search()) {
            return true;
        }

        return in_array('store', $enabled_locations, true) && $this->is_store_page_request();
    }

    public function enqueue_assets() {
        if (!$this->should_load_on_current_page()) {
            return;
        }

        $settings = $this->get_settings();
        $css_file = plugin_dir_path(__FILE__) . 'assets/brieflyai.css';
        $js_file = plugin_dir_path(__FILE__) . 'assets/brieflyai.js';
        $css_version = file_exists($css_file) ? (string) filemtime($css_file) : '1.0.1';
        $js_version = file_exists($js_file) ? (string) filemtime($js_file) : '1.0.1';

        wp_enqueue_style(
            'brieflyai-css',
            plugin_dir_url(__FILE__) . 'assets/brieflyai.css',
            [],
            $css_version
        );

        wp_enqueue_script(
            'brieflyai-js',
            plugin_dir_url(__FILE__) . 'assets/brieflyai.js',
            [],
            $js_version,
            true
        );

        wp_localize_script('brieflyai-js', 'brieflyAIConfig', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('psg_summarize_nonce'),
            'buttonLabel' => $settings['button_label'],
            'summaryLength' => isset($this->summary_lengths[$settings['summary_length']]) ? $this->summary_lengths[$settings['summary_length']]['label'] : 'Quick',
            'summaryMode' => isset($this->summary_modes[$settings['summary_mode']]) ? $this->summary_modes[$settings['summary_mode']]['label'] : 'Custom sections',
            'postId' => is_singular() ? get_the_ID() : 0,
            'pageTitle' => wp_get_document_title(),
            'pageUrl' => $this->get_current_page_url(),
            'canRefresh' => current_user_can('manage_options'),
        ]);
    }

    public function render_ui() {
        if (!$this->should_load_on_current_page()) {
            return;
        }
        $settings = $this->get_settings();
        ?>
        <div id="psg-summarizer-root">
            <button id="psg-summarize-btn" type="button" aria-label="Summarize page">
                <span class="psg-btn-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" focusable="false" aria-hidden="true">
                        <path d="M12 2.75l1.54 4.37 4.37 1.54-4.37 1.54L12 14.57l-1.54-4.37-4.37-1.54 4.37-1.54L12 2.75zm6.25 10.5l.93 2.57 2.57.93-2.57.93-.93 2.57-.93-2.57-2.57-.93 2.57-.93.93-2.57z"></path>
                    </svg>
                </span>
                <span class="psg-btn-label"><?php echo esc_html($settings['button_label']); ?></span>
            </button>

            <div id="psg-summary-panel" class="psg-hidden" role="dialog" aria-modal="false" aria-labelledby="psg-summary-title" aria-describedby="psg-summary-content">
                <div class="psg-panel-header">
                    <div class="psg-panel-heading">
                        <span class="psg-panel-title-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" focusable="false" aria-hidden="true">
                                <path d="M4 5.5A2.5 2.5 0 0 1 6.5 3h11A2.5 2.5 0 0 1 20 5.5v13a2.5 2.5 0 0 1-2.5 2.5h-11A2.5 2.5 0 0 1 4 18.5v-13zm4 1.5a1 1 0 0 0 0 2h8a1 1 0 1 0 0-2H8zm0 4a1 1 0 0 0 0 2h8a1 1 0 1 0 0-2H8zm0 4a1 1 0 0 0 0 2h5a1 1 0 1 0 0-2H8z"></path>
                            </svg>
                        </span>
                        <div>
                            <strong id="psg-summary-title">Page Summary</strong>
                            <span>Generated from this page</span>
                        </div>
                    </div>
                    <button id="psg-close-panel" type="button" aria-label="Close summary">&times;</button>
                </div>
                <div class="psg-panel-toolbar psg-copy-toolbar">
                    <div class="psg-panel-actions">
                        <button id="psg-copy-summary" type="button" class="psg-secondary-btn" disabled>Copy</button>
                        <?php if (current_user_can('manage_options')) : ?>
                            <button id="psg-refresh-summary" type="button" class="psg-secondary-btn" aria-label="Regenerate this summary">Regenerate</button>
                        <?php endif; ?>
                    </div>
                    <span id="psg-summary-status" class="psg-summary-status" role="status" aria-live="polite"></span>
                </div>
                <div id="psg-summary-content" tabindex="-1" aria-live="polite" aria-busy="false">
                    <div class="psg-empty-state">
                        <div class="psg-empty-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" focusable="false" aria-hidden="true">
                                <path d="M12 2.75l1.54 4.37 4.37 1.54-4.37 1.54L12 14.57l-1.54-4.37-4.37-1.54 4.37-1.54L12 2.75zm6.25 10.5l.93 2.57 2.57.93-2.57.93-.93 2.57-.93-2.57-2.57-.93 2.57-.93.93-2.57z"></path>
                            </svg>
                        </div>
                        <div>
                            <strong>Ready to summarize</strong>
                            <p>Generate a clear page summary and reuse it until this page changes.</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }

    private function get_summary_lengths() {
        return $this->summary_lengths;
    }

    private function get_summary_modes() {
        return $this->summary_modes;
    }

    private function get_available_post_type_options() {
        $options = [];
        $post_types = get_post_types([], 'objects');
        $common_post_types = ['page', 'post', 'product'];

        foreach ($common_post_types as $post_type) {
            if (!isset($post_types[$post_type])) {
                continue;
            }

            $post_type_object = $post_types[$post_type];
            $options[$post_type] = !empty($post_type_object->labels->name)
                ? $post_type_object->labels->name
                : $post_type_object->label;
        }

        return $options;
    }

    private function get_available_location_options() {
        return [
            'home' => 'Homepage',
            'blog' => 'Blog index',
            'archives' => 'Archive pages',
            'search' => 'Search results',
            'store' => 'Store pages',
        ];
    }

    private function get_available_sections() {
        return [
            'overview' => [
                'label' => 'Overview',
                'heading' => 'Overview',
                'format' => 'one short paragraph',
            ],
            'key_points' => [
                'label' => 'Key Points',
                'heading' => 'Key Points',
                'format' => 'bullet points only',
            ],
            'challenges' => [
                'label' => 'Main Challenges',
                'heading' => 'Main Challenges',
                'format' => 'bullet points only',
            ],
            'recommendations' => [
                'label' => 'Solutions / Recommendations',
                'heading' => 'Solutions / Recommendations',
                'format' => 'bullet points only',
            ],
            'takeaway' => [
                'label' => 'Short Takeaway',
                'heading' => 'Short Takeaway',
                'format' => 'one short sentence',
            ],
        ];
    }

    private function get_summary_meta_key($requested_length) {
        return '_psg_saved_summary_' . $this->cache_version . '_' . $requested_length;
    }

    private function get_summary_option_key($page_url, $requested_length) {
        return 'psg_saved_summary_' . $this->cache_version . '_' . $requested_length . '_' . md5(untrailingslashit($page_url));
    }

    private function get_summary_lock_key($post_id, $page_url, $requested_length, $content_hash) {
        return 'brieflyai_lock_' . md5((int) $post_id . '|' . untrailingslashit($page_url) . '|' . $requested_length . '|' . $content_hash);
    }

    private function get_current_page_url() {
        global $wp;

        if (isset($wp) && isset($wp->request)) {
            return home_url(add_query_arg([], $wp->request));
        }

        $request_uri = isset($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '/';

        return home_url($request_uri);
    }

    private function build_content_hash($model, $page_content, $settings = [], $include_mode = true) {
        $generation_settings = [
            'summary_length' => isset($settings['summary_length']) ? $settings['summary_length'] : '',
            'tone' => isset($settings['tone']) ? $settings['tone'] : '',
            'audience' => isset($settings['audience']) ? $settings['audience'] : '',
            'summary_sections' => isset($settings['summary_sections']) ? $settings['summary_sections'] : [],
            'custom_instructions' => isset($settings['custom_instructions']) ? $settings['custom_instructions'] : '',
        ];

        if ($include_mode) {
            $generation_settings['summary_mode'] = isset($settings['summary_mode']) ? $settings['summary_mode'] : 'structured';
        }

        return md5($this->cache_version . '|' . $model . '|' . wp_json_encode($generation_settings) . '|' . $page_content);
    }

    private function saved_summary_matches($saved_summary, $content_hash, $model, $legacy_content_hash = '') {
        if (!$saved_summary || $saved_summary['model'] !== $model) {
            return false;
        }

        return $saved_summary['content_hash'] === $content_hash
            || (!empty($legacy_content_hash) && $saved_summary['content_hash'] === $legacy_content_hash);
    }

    private function normalize_saved_summary($record) {
        if (!is_array($record)) {
            return null;
        }

        if (empty($record['summary']) || empty($record['content_hash']) || empty($record['model'])) {
            return null;
        }

        return [
            'summary' => (string) $record['summary'],
            'content_hash' => (string) $record['content_hash'],
            'model' => (string) $record['model'],
            'generated_at' => isset($record['generated_at']) ? (string) $record['generated_at'] : '',
            'mode' => isset($record['mode']) ? (string) $record['mode'] : '',
        ];
    }

    private function get_saved_summary_record($post_id, $page_url, $requested_length) {
        if ($post_id) {
            $record = get_post_meta($post_id, $this->get_summary_meta_key($requested_length), true);
        } else {
            if (empty($page_url)) {
                return null;
            }

            $record = get_option($this->get_summary_option_key($page_url, $requested_length), null);
        }

        return $this->normalize_saved_summary($record);
    }

    private function save_summary_record($post_id, $page_url, $requested_length, $summary, $content_hash, $model, $settings = []) {
        $record = [
            'summary' => $summary,
            'content_hash' => $content_hash,
            'model' => $model,
            'length' => $requested_length,
            'mode' => isset($settings['summary_mode']) ? $settings['summary_mode'] : 'structured',
            'generated_at' => current_time('mysql'),
        ];

        if ($post_id) {
            update_post_meta($post_id, $this->get_summary_meta_key($requested_length), $record);
            return;
        }

        if (!empty($page_url)) {
            update_option($this->get_summary_option_key($page_url, $requested_length), $record, false);
        }
    }

    private function limit_content_length($content) {
        $content = preg_replace('/\s+/', ' ', (string) $content);
        $content = trim($content);

        if (mb_strlen($content) > $this->max_content_length) {
            $content = mb_substr($content, 0, $this->max_content_length) . '...';
        }

        return $content;
    }

    private function clean_html_to_text($html) {
        $html = (string) $html;

        $html = preg_replace('#<(script|style|noscript|iframe|form|nav|footer|header|aside)(.*?)>(.*?)</\1>#is', ' ', $html);
        $html = preg_replace('#<!--(.*?)-->#s', ' ', $html);

        $html = preg_replace_callback('#<img[^>]+>#i', function ($matches) {
            $text_parts = [];

            foreach (['alt', 'title'] as $attribute) {
                if (preg_match('/\s' . $attribute . '\s*=\s*([\'"])(.*?)\1/i', $matches[0], $attribute_match) && !empty($attribute_match[2])) {
                    $text_parts[] = $attribute === 'alt' ? 'Image alt: ' . $attribute_match[2] : 'Image title: ' . $attribute_match[2];
                }
            }

            return empty($text_parts) ? ' ' : ' ' . implode('. ', $text_parts) . '. ';
        }, $html);

        $html = preg_replace('#<(figcaption|caption)(.*?)>#i', "\n$1: ", $html);
        $html = preg_replace('#</(p|div|section|article|li|h1|h2|h3|h4|h5|h6|figcaption|caption)>#i', "\n", $html);
        $text = wp_strip_all_tags($html, true);
        $text = html_entity_decode($text, ENT_QUOTES, get_bloginfo('charset') ?: 'UTF-8');

        return $this->limit_content_length($text);
    }

    private function get_post_page_url($post_id) {
        $permalink = get_permalink($post_id);
        return $permalink ? $permalink : '';
    }

    private function extract_product_context($post_id) {
        if (get_post_type($post_id) !== 'product' || !function_exists('wc_get_product')) {
            return '';
        }

        $product = wc_get_product($post_id);

        if (!$product) {
            return '';
        }

        $parts = [];
        $price = $product->get_price();

        if ($price !== '') {
            $parts[] = 'Price: ' . wp_strip_all_tags(wc_price($price), true);
        }

        if ($product->get_sku()) {
            $parts[] = 'SKU: ' . $product->get_sku();
        }

        if ($product->get_short_description()) {
            $parts[] = 'Short description: ' . $this->clean_html_to_text($product->get_short_description());
        }

        $attributes = [];
        foreach ($product->get_attributes() as $attribute) {
            if (!is_object($attribute)) {
                continue;
            }

            $label = wc_attribute_label($attribute->get_name());
            $values = $attribute->is_taxonomy()
                ? wc_get_product_terms($post_id, $attribute->get_name(), ['fields' => 'names'])
                : $attribute->get_options();

            if (!empty($values)) {
                $attributes[] = $label . ': ' . implode(', ', array_map('wp_strip_all_tags', $values));
            }
        }

        if ($attributes) {
            $parts[] = 'Product attributes: ' . implode('; ', $attributes);
        }

        return $parts ? "\n\nProduct Context:\n" . $this->limit_content_length(implode("\n", $parts)) : '';
    }

    private function extract_clean_content_from_post($post_id) {
        $post = get_post($post_id);

        if (!$post) {
            return '';
        }

        $title = get_the_title($post_id);
        $url = $this->get_post_page_url($post_id);
        $raw_content = preg_replace('/\[brieflyai_summary[^\]]*\]/i', '', $post->post_content);
        $content = apply_filters('the_content', $raw_content);
        $excerpt = has_excerpt($post_id) ? get_the_excerpt($post_id) : '';
        $image_context = '';

        if (has_post_thumbnail($post_id)) {
            $thumbnail_id = get_post_thumbnail_id($post_id);
            $alt = get_post_meta($thumbnail_id, '_wp_attachment_image_alt', true);
            $caption = wp_get_attachment_caption($thumbnail_id);
            $image_bits = array_filter([
                $alt ? 'Featured image alt: ' . $alt : '',
                $caption ? 'Featured image caption: ' . $caption : '',
            ]);

            if ($image_bits) {
                $image_context = "\n\nImage Context:\n" . implode("\n", $image_bits);
            }
        }

        $content = $this->clean_html_to_text($content);
        $excerpt_text = $excerpt ? "\nExcerpt: " . $this->limit_content_length($excerpt) : '';
        $product_context = $this->extract_product_context($post_id);

        return "Page Title: {$title}\nPage URL: {$url}{$excerpt_text}{$product_context}{$image_context}\n\nPage Content:\n{$content}";
    }

    private function is_store_page_request() {
        $request_uri = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '';
        $path = wp_parse_url($request_uri, PHP_URL_PATH);

        return is_string($path) && preg_match('#/(demo/)?store/[^/]+/?#', $path);
    }

    private function extract_clean_content_from_request() {
        $title = isset($_POST['page_title']) ? sanitize_text_field(wp_unslash($_POST['page_title'])) : '';
        $url = isset($_POST['page_url']) ? esc_url_raw(wp_unslash($_POST['page_url'])) : '';
        $content = isset($_POST['page_text']) ? sanitize_textarea_field(wp_unslash($_POST['page_text'])) : '';

        $content = $this->limit_content_length($content);

        return "Page Title: {$title}\nPage URL: {$url}\n\nPage Content:\n{$content}";
    }

    private function get_summary_context($post_id, $page_url = '') {
        $post_id = absint($post_id);

        if ($post_id && get_post($post_id)) {
            return [
                'content' => $this->extract_clean_content_from_post($post_id),
                'title' => get_the_title($post_id),
                'url' => $this->get_post_page_url($post_id),
                'is_product' => get_post_type($post_id) === 'product',
            ];
        }

        $title = isset($_POST['page_title']) ? sanitize_text_field(wp_unslash($_POST['page_title'])) : '';

        return [
            'content' => $this->extract_clean_content_from_request(),
            'title' => $title,
            'url' => $page_url,
            'is_product' => false,
        ];
    }

    private function build_summary_prompt($page_content, $settings, $requested_length, $is_product = false) {
        $summary_lengths = $this->get_summary_lengths();
        $summary_modes = $this->get_summary_modes();
        $requested_mode = isset($settings['summary_mode'], $summary_modes[$settings['summary_mode']]) ? $settings['summary_mode'] : 'structured';
        $available_sections = $this->get_available_sections();
        $selected_section_keys = !empty($settings['summary_sections']) && is_array($settings['summary_sections'])
            ? array_values(array_intersect($settings['summary_sections'], array_keys($available_sections)))
            : ['overview', 'key_points', 'takeaway'];

        if ($requested_mode === 'faq') {
            $selected_section_keys = ['overview', 'key_points', 'takeaway'];
            $available_sections['overview']['heading'] = 'FAQ';
            $available_sections['overview']['format'] = '3 to 5 concise question-and-answer items';
            $available_sections['key_points']['heading'] = 'Key Details';
            $available_sections['key_points']['format'] = 'bullet points only';
            $available_sections['takeaway']['heading'] = 'Short Answer';
            $available_sections['takeaway']['format'] = 'one short sentence';
        } elseif ($requested_mode === 'social_caption') {
            $selected_section_keys = ['overview', 'takeaway'];
            $available_sections['overview']['heading'] = 'Caption';
            $available_sections['overview']['format'] = 'one short social caption';
            $available_sections['takeaway']['heading'] = 'CTA';
            $available_sections['takeaway']['format'] = 'one short call to action if appropriate';
        } elseif ($requested_mode === 'key_takeaways') {
            $selected_section_keys = ['key_points', 'takeaway'];
            $available_sections['key_points']['heading'] = 'Key Takeaways';
            $available_sections['key_points']['format'] = 'bullet points only';
            $available_sections['takeaway']['heading'] = 'Bottom Line';
            $available_sections['takeaway']['format'] = 'one short sentence';
        } elseif ($requested_mode === 'bullet_points') {
            $selected_section_keys = ['key_points', 'recommendations', 'takeaway'];
        } elseif ($requested_mode === 'quick_summary') {
            $selected_section_keys = ['overview', 'takeaway'];
        } elseif ($requested_mode === 'detailed_summary' && !in_array('key_points', $selected_section_keys, true)) {
            array_splice($selected_section_keys, min(1, count($selected_section_keys)), 0, 'key_points');
        }

        if ($is_product) {
            $available_sections = array_merge($available_sections, [
                'features' => [
                    'label' => 'Key Features',
                    'heading' => 'Key Features',
                    'format' => 'bullet points only',
                ],
                'fit' => [
                    'label' => 'Who It Is For',
                    'heading' => 'Who It Is For',
                    'format' => 'one short paragraph',
                ],
                'pros_cons' => [
                    'label' => 'Pros / Cons',
                    'heading' => 'Pros / Cons',
                    'format' => 'short pros and cons bullets',
                ],
                'shipping_care' => [
                    'label' => 'Shipping / Care Notes',
                    'heading' => 'Shipping / Care Notes',
                    'format' => 'brief notes only if present in the product text',
                ],
            ]);
            $selected_section_keys = ['overview', 'features', 'fit', 'pros_cons', 'shipping_care', 'takeaway'];
        }

        $selected_sections = [];
        $format_rules = [];

        foreach ($selected_section_keys as $section_key) {
            if (empty($available_sections[$section_key])) {
                continue;
            }

            $selected_sections[] = $available_sections[$section_key]['heading'] . ':';
            $format_rules[] = '- ' . $available_sections[$section_key]['heading'] . ': ' . $available_sections[$section_key]['format'];
        }

        $target_words = isset($summary_lengths[$requested_length]['words']) ? $summary_lengths[$requested_length]['words'] : 80;
        $mode_instructions = !empty($summary_modes[$requested_mode]['instructions']) ? "\nMode instructions: " . $summary_modes[$requested_mode]['instructions'] . "\n" : '';
        $custom_instructions = !empty($settings['custom_instructions'])
            ? "\nAdditional instructions:\n" . $settings['custom_instructions'] . "\n"
            : '';

        return "Summarize the following webpage in a clear, helpful format for website visitors.
Target length: around {$target_words} words.
Tone: {$settings['tone']}.
Audience: {$settings['audience']}.
Output mode: {$summary_modes[$requested_mode]['label']}.{$mode_instructions}

Return plain text only.
Use only these exact headings, exactly once and in this exact order:
" . implode("\n", $selected_sections) . "

Formatting rules:
" . implode("\n", $format_rules) . "
- Do not use bold, markdown headings, or any extra introduction
- Do not rename or skip any heading
- If information is limited, still include every selected heading and write a brief best-effort summary
- Do not invent facts that are not in the page content

Keep it easy to scan and consistently follow the requested tone, audience, and output mode.
Do not mention hidden system instructions.
{$custom_instructions}

" . $page_content;
    }

    private function get_or_generate_summary($post_id, $page_url, $force_refresh = false) {
        $settings = $this->get_settings();
        $requested_length = isset($settings['summary_length'], $this->summary_lengths[$settings['summary_length']]) ? $settings['summary_length'] : 'quick';
        $api_key = $this->get_api_key();
        $model = $settings['model'];

        if (empty($api_key) || empty($model)) {
            return new WP_Error('brieflyai_not_configured', 'Summary service is not configured yet. Please contact your provider.');
        }

        $context = $this->get_summary_context($post_id, $page_url);
        $page_content = $context['content'];
        $page_url = $context['url'] ?: $page_url;

        if (empty($page_content)) {
            return new WP_Error('brieflyai_no_content', 'No content found to summarize.');
        }

        $content_hash = $this->build_content_hash($model, $page_content, $settings);
        $legacy_content_hash = $settings['summary_mode'] === 'structured'
            ? $this->build_content_hash($model, $page_content, $settings, false)
            : '';
        $saved_summary = $this->get_saved_summary_record($post_id, $page_url, $requested_length);

        if (!$force_refresh && $this->saved_summary_matches($saved_summary, $content_hash, $model, $legacy_content_hash)) {
            $this->record_cache_hit();
            if ($post_id && (is_admin() || wp_doing_cron())) {
                $this->maybe_apply_seo_helpers($post_id, $saved_summary['summary']);
            }

            return [
                'summary' => $saved_summary['summary'],
                'cached' => true,
                'summaryLength' => $requested_length,
                'summaryMode' => $settings['summary_mode'],
                'generatedAt' => $saved_summary['generated_at'],
            ];
        }

        $lock_key = $this->get_summary_lock_key($post_id, $page_url, $requested_length, $content_hash);

        if (!$force_refresh && get_transient($lock_key)) {
            sleep(2);
            $saved_summary = $this->get_saved_summary_record($post_id, $page_url, $requested_length);

            if ($this->saved_summary_matches($saved_summary, $content_hash, $model, $legacy_content_hash)) {
                $this->record_cache_hit();
                if ($post_id && (is_admin() || wp_doing_cron())) {
                    $this->maybe_apply_seo_helpers($post_id, $saved_summary['summary']);
                }

                return [
                    'summary' => $saved_summary['summary'],
                    'cached' => true,
                    'summaryLength' => $requested_length,
                    'summaryMode' => $settings['summary_mode'],
                    'generatedAt' => $saved_summary['generated_at'],
                ];
            }

            return [
                'pending' => true,
                'retryAfter' => 3,
                'message' => 'Summary is being prepared. Please wait a moment.',
            ];
        }

        if (!$this->can_generate_new_summary()) {
            return new WP_Error('brieflyai_allowance_used', 'This site has used all summaries included this month. Saved summaries can still be viewed. Contact your provider to add more summaries.');
        }

        set_transient($lock_key, 1, 45);
        $prompt = $this->build_summary_prompt($page_content, $settings, $requested_length, !empty($context['is_product']));
        $body = [
            'contents' => [
                [
                    'parts' => [
                        ['text' => $prompt]
                    ]
                ]
            ]
        ];

        $started_at = microtime(true);
        $provider_result = $this->request_summary_with_fallbacks($api_key, $model, $body);
        $elapsed_seconds = microtime(true) - $started_at;

        if (!$provider_result || is_wp_error($provider_result['response'])) {
            $error_message = $provider_result && is_wp_error($provider_result['response'])
                ? 'Request failed: ' . $provider_result['response']->get_error_message()
                : 'Request failed before reaching the summary provider.';
            $this->record_api_failure($error_message);
            delete_transient($lock_key);
            return new WP_Error('brieflyai_request_failed', 'The summary could not be created right now. Please try again in a moment.');
        }

        $status_code = $provider_result['status_code'];
        $data = $provider_result['data'];

        if ($status_code < 200 || $status_code >= 300) {
            $provider_error = $this->get_summary_provider_error($data, $status_code);
            $this->record_api_failure($provider_error);
            delete_transient($lock_key);

            return new WP_Error(
                'brieflyai_provider_failed',
                $this->is_temporary_provider_status($status_code)
                    ? 'The summary service is busy right now. Please try again in a moment.'
                    : 'The summary could not be created right now. Please contact the site owner.'
            );
        }

        $summary = '';
        if (!empty($data['candidates'][0]['content']['parts'])) {
            foreach ($data['candidates'][0]['content']['parts'] as $part) {
                if (!empty($part['text'])) {
                    $summary .= $part['text'];
                }
            }
        }

        $summary = trim($summary);

        if (empty($summary)) {
            $this->record_api_failure('The summary API returned no content.');
            delete_transient($lock_key);
            return new WP_Error('brieflyai_empty_response', 'The summary could not be created right now. Please try again in a moment.');
        }

        $usage_metadata = isset($data['usageMetadata']) && is_array($data['usageMetadata']) ? $data['usageMetadata'] : [];
        $this->record_api_success($requested_length, $usage_metadata, $elapsed_seconds, $post_id, $page_url, $context['title']);
        $this->save_summary_record($post_id, $page_url, $requested_length, $summary, $content_hash, $model, $settings);
        $this->maybe_apply_seo_helpers($post_id, $summary);
        delete_transient($lock_key);

        return [
            'summary' => $summary,
            'cached' => false,
            'summaryLength' => $requested_length,
            'summaryMode' => $settings['summary_mode'],
            'generatedAt' => current_time('mysql'),
        ];
    }

    private function get_current_saved_post_summary($post_id) {
        $settings = $this->get_settings();
        $requested_length = isset($settings['summary_length'], $this->summary_lengths[$settings['summary_length']]) ? $settings['summary_length'] : 'quick';
        $model = $settings['model'];
        $context = $this->get_summary_context($post_id, $this->get_post_page_url($post_id));
        $content_hash = $this->build_content_hash($model, $context['content'], $settings);
        $legacy_content_hash = $settings['summary_mode'] === 'structured'
            ? $this->build_content_hash($model, $context['content'], $settings, false)
            : '';
        $saved_summary = $this->get_saved_summary_record($post_id, $context['url'], $requested_length);

        return $this->saved_summary_matches($saved_summary, $content_hash, $model, $legacy_content_hash)
            ? $saved_summary
            : null;
    }

    public function render_summary_shortcode($atts = []) {
        if (!is_singular()) {
            return '<div class="brieflyai-shortcode-summary brieflyai-shortcode-empty">BrieflyAI summary is available on individual posts and pages.</div>';
        }

        $post_id = get_the_ID();
        $settings = $this->get_settings();
        $saved_summary = $this->get_current_saved_post_summary($post_id);

        if (!$saved_summary && !empty($settings['shortcode_auto_generate'])) {
            $result = $this->get_or_generate_summary($post_id, $this->get_post_page_url($post_id), false);
            $saved_summary = !is_wp_error($result) && empty($result['pending']) ? ['summary' => $result['summary']] : null;
        }

        if (!$saved_summary) {
            return '<div class="brieflyai-shortcode-summary brieflyai-shortcode-empty">No BrieflyAI summary is available yet.</div>';
        }

        return '<div class="brieflyai-shortcode-summary">' . wpautop(esc_html($saved_summary['summary'])) . '</div>';
    }

    public function handle_admin_preview() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to preview BrieflyAI summaries.', 'brieflyai'));
        }

        check_admin_referer('brieflyai_preview_summary');

        $post_id = isset($_POST['brieflyai_preview_post_id']) ? absint($_POST['brieflyai_preview_post_id']) : 0;
        $force_refresh = !empty($_POST['brieflyai_preview_refresh']);
        $redirect_url = admin_url('admin.php?page=brieflyai');

        if (!$post_id || !get_post($post_id)) {
            wp_safe_redirect(add_query_arg([
                'brieflyai_preview_error' => 'Choose a valid post or page to preview.',
            ], $redirect_url));
            exit;
        }

        $result = $this->get_or_generate_summary($post_id, $this->get_post_page_url($post_id), $force_refresh);

        if (is_wp_error($result)) {
            wp_safe_redirect(add_query_arg([
                'brieflyai_preview_post_id' => $post_id,
                'brieflyai_preview_error' => $result->get_error_message(),
            ], $redirect_url));
            exit;
        }

        wp_safe_redirect(add_query_arg([
            'brieflyai_preview_post_id' => $post_id,
            'brieflyai_preview_done' => empty($result['cached']) ? 'generated' : 'cached',
        ], $redirect_url));
        exit;
    }

    public function schedule_summary_generation_on_publish($new_status, $old_status, $post) {
        if (!$post instanceof WP_Post || $new_status !== 'publish' || wp_is_post_revision($post->ID) || wp_is_post_autosave($post->ID)) {
            return;
        }

        $settings = $this->get_settings();
        $enabled_post_types = isset($settings['enabled_post_types']) && is_array($settings['enabled_post_types']) ? $settings['enabled_post_types'] : [];

        if (!in_array($post->post_type, $enabled_post_types, true)) {
            return;
        }

        if (!wp_next_scheduled('brieflyai_generate_post_summary_event', [$post->ID])) {
            wp_schedule_single_event(time() + 60, 'brieflyai_generate_post_summary_event', [$post->ID]);
        }
    }

    public function generate_summary_for_post_event($post_id) {
        $post_id = absint($post_id);

        if (!$post_id || get_post_status($post_id) !== 'publish') {
            return;
        }

        $this->get_or_generate_summary($post_id, $this->get_post_page_url($post_id), false);
    }

    private function build_seo_description_from_summary($summary) {
        $text = preg_replace('/^[A-Za-z0-9 \/]+:\s*/m', '', (string) $summary);
        $text = preg_replace('/\s+/', ' ', wp_strip_all_tags($text, true));
        $text = trim($text);

        if (mb_strlen($text) > 155) {
            $text = rtrim(mb_substr($text, 0, 152), " \t\n\r\0\x0B.,;:") . '...';
        }

        return $text;
    }

    private function maybe_apply_seo_helpers($post_id, $summary) {
        $post_id = absint($post_id);

        if (!$post_id) {
            return;
        }

        $settings = $this->get_settings();
        $description = $this->build_seo_description_from_summary($summary);

        if (empty($description)) {
            return;
        }

        $overwrite = !empty($settings['seo_overwrite_existing']);

        if (!empty($settings['seo_meta_description'])) {
            $existing = get_post_meta($post_id, '_brieflyai_meta_description', true);
            if ($overwrite || empty($existing)) {
                update_post_meta($post_id, '_brieflyai_meta_description', $description);
            }
        }

        if (!empty($settings['seo_og_description'])) {
            $existing = get_post_meta($post_id, '_brieflyai_og_description', true);
            if ($overwrite || empty($existing)) {
                update_post_meta($post_id, '_brieflyai_og_description', $description);
            }
        }

        if (!empty($settings['seo_post_excerpt'])) {
            $post = get_post($post_id);
            if ($post && ($overwrite || empty($post->post_excerpt))) {
                wp_update_post([
                    'ID' => $post_id,
                    'post_excerpt' => $description,
                ]);
            }
        }
    }

    public function render_seo_meta_tags() {
        if (!is_singular()) {
            return;
        }

        $settings = $this->get_settings();
        $post_id = get_the_ID();

        if (!empty($settings['seo_meta_description'])) {
            $description = get_post_meta($post_id, '_brieflyai_meta_description', true);
            if ($description) {
                echo '<meta name="description" content="' . esc_attr($description) . '">' . "\n";
            }
        }

        if (!empty($settings['seo_og_description'])) {
            $description = get_post_meta($post_id, '_brieflyai_og_description', true);
            if ($description) {
                echo '<meta property="og:description" content="' . esc_attr($description) . '">' . "\n";
            }
        }
    }

    public function handle_summary_request() {
        check_ajax_referer('psg_summarize_nonce', 'nonce');

        $post_id = isset($_POST['post_id']) ? absint($_POST['post_id']) : 0;
        $page_url = isset($_POST['page_url']) ? esc_url_raw(wp_unslash($_POST['page_url'])) : '';
        $force_refresh = !empty($_POST['force_refresh']) && current_user_can('manage_options');
        $result = $this->get_or_generate_summary($post_id, $page_url, $force_refresh);

        if (is_wp_error($result)) {
            $status = $result->get_error_code() === 'brieflyai_allowance_used' ? 429 : 500;
            wp_send_json_error(['message' => $result->get_error_message()], $status);
        }

        wp_send_json_success($result);
    }
}

new BrieflyAI_Plugin();
