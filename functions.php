<?php
/**
 * Backend Functions for SEC Filing Analysis Tool
 */

// ============================================================================
// UTILITY FUNCTIONS
// ============================================================================

function load_env() {
    // Settings come from the real environment or from a .env file (copy .env.example). Keep the file outside the web root when you can:
    // set SECRAG_ENV_FILE to its path. Values already present in the environment win over the file.
    $env_file = getenv('SECRAG_ENV_FILE') ?: __DIR__ . '/.env';
    if (is_readable($env_file)) {
        $lines = file($env_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            if (strpos(trim($line), '#') === 0) continue;
            if (strpos($line, '=') === false) continue;
            list($key, $value) = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value);
            if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && substr($value, -1) === $value[0]) {
                $value = substr($value, 1, -1);
            }
            if (getenv($key) === false) {
                $_ENV[$key] = $value;
                putenv($key . '=' . $value);
            }
        }
    }
}

function env_value($name, $default = null) {
    $v = getenv($name);
    if ($v === false || $v === '') {
        $v = $_ENV[$name] ?? null;
    }
    return ($v === null || $v === '') ? $default : $v;
}

function vision_configured() {
    return env_value('VISION_API_URL') !== null && (env_value('VISION_API_KEY') ?? env_value('LLM_API_KEY')) !== null;
}

// Spreadsheet programs run cells that start with = + - @ as formulas; prefix them so exported text stays text.
function csv_safe($value) {
    $value = (string)$value;
    return ($value !== '' && strpos("=+-@\t\r", $value[0]) !== false) ? "'" . $value : $value;
}

function session_resume() {
    /**
     * Long requests release the session lock at their start (session_write_close) so the browser's progress polling and other
     * requests are not blocked behind them. Call this before writing to $_SESSION: it reopens the session without sending another cookie.
     */
    if (session_status() !== PHP_SESSION_ACTIVE) {
        @session_start(['use_cookies' => 0, 'use_only_cookies' => 1]);
    }
}

function progress_file() {
    /**
     * One progress file per browser session and user, so two people running loads at the same time do not see each other's progress.
     * session_id() still returns the id after session_write_close(), so the long request and the polling requests agree on the name.
     */
    $who = (session_id() ?: ($_COOKIE[session_name()] ?? 'none')) . '|' . ($_SERVER['REMOTE_USER'] ?? 'local');
    return DATA_DIR . '/progress_' . substr(md5($who), 0, 16) . '.json';
}

function purge_old_progress_files() {
    foreach (glob(DATA_DIR . '/progress_*.json') ?: [] as $f) {
        if (time() - @filemtime($f) > 86400) {
            @unlink($f);
        }
    }
}

function update_progress($percent, $message, $details = '') {
    /**
     * Update progress file for client polling
     */
    $progress_file = progress_file();
    $progress = [
        'percent' => $percent,
        'message' => $message,
        'details' => $details,
        'timestamp' => time()
    ];
    file_put_contents($progress_file, json_encode($progress));
    if (mt_rand(1, 50) === 1) {
        purge_old_progress_files();
    }
}

function get_current_progress() {
    /**
     * Get current progress from file
     */
    $progress_file = progress_file();

    if (!file_exists($progress_file)) {
        return ['percent' => 0, 'message' => 'Starting...', 'details' => ''];
    }

    $progress = json_decode(file_get_contents($progress_file), true);

    // Clear old progress (>5 minutes old)
    if (time() - $progress['timestamp'] > 300) {
        @unlink($progress_file);
        return ['percent' => 0, 'message' => 'Idle', 'details' => ''];
    }

    return $progress;
}

function is_sec_url($url) {
    $p = parse_url($url);
    $host = strtolower($p['host'] ?? '');
    return ($p['scheme'] ?? '') === 'https' && ($host === 'sec.gov' || substr($host, -8) === '.sec.gov');
}

function make_request($url, $method = 'GET', $headers = [], $data = null, $proxy_env = 'SEC_PROXY') {
    // $proxy_env names the environment variable holding an optional proxy URL for this request (SEC downloads: SEC_PROXY; model API: LLM_PROXY).
    if (USER_AGENT === '') {
        throw new Exception("SEC_USER_AGENT is not set. The SEC requires a descriptive User-Agent with a contact address, for example \"Your Name your.email@example.com\". Set it in .env.");
    }

    // Filing text, exhibits and images are only ever fetched from sec.gov, so a link inside a filing cannot make the server request other hosts.
    if ($proxy_env === 'SEC_PROXY' && !is_sec_url($url)) {
        throw new Exception("Refusing to fetch a non-SEC address");
    }

    $ch = curl_init();

    $default_headers = [
        'User-Agent: ' . USER_AGENT,
        'Accept: */*'
    ];

    $all_headers = array_merge($default_headers, $headers);

    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $all_headers);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
    curl_setopt($ch, CURLOPT_TIMEOUT, 120);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

    $proxy = env_value($proxy_env);
    if ($proxy) {
        curl_setopt($ch, CURLOPT_PROXY, $proxy);
    }

    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
    }

    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);

    curl_close($ch);

    if ($error) {
        throw new Exception("cURL error: $error");
    }

    return ['body' => $response, 'code' => $http_code];
}

function clean_text($text) {
    $text = preg_replace('/\s+/', ' ', $text);
    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);
    return trim($text);
}

function chunk_text($text, $chunk_size = 1000, $overlap = 200) {
    $chunks = [];
    $words = [];
    foreach (preg_split('/\s+/', $text) as $w) {
        // A "word" with no spaces (an encoded image, a long table rule) must not become one over-long chunk the embedding model rejects.
        if (strlen($w) > $chunk_size) {
            foreach (str_split($w, $chunk_size) as $piece) {
                $words[] = $piece;
            }
        } else {
            $words[] = $w;
        }
    }
    $current_chunk = [];
    $current_length = 0;

    foreach ($words as $word) {
        $word_length = strlen($word) + 1;

        if ($current_length + $word_length > $chunk_size && !empty($current_chunk)) {
            $chunks[] = implode(' ', $current_chunk);
            $overlap_words = (int)($overlap / 5);
            $current_chunk = array_slice($current_chunk, -$overlap_words);
            while ($current_chunk && strlen(implode(' ', $current_chunk)) > $overlap) {
                array_shift($current_chunk);
            }
            $current_length = strlen(implode(' ', $current_chunk));
        }

        $current_chunk[] = $word;
        $current_length += $word_length;
    }

    if (!empty($current_chunk)) {
        $chunks[] = implode(' ', $current_chunk);
    }

    return $chunks;
}

function cosine_similarity($vec1, $vec2) {
    $dot_product = 0;
    $mag1 = 0;
    $mag2 = 0;

    for ($i = 0; $i < count($vec1); $i++) {
        $dot_product += $vec1[$i] * $vec2[$i];
        $mag1 += $vec1[$i] * $vec1[$i];
        $mag2 += $vec2[$i] * $vec2[$i];
    }

    $mag1 = sqrt($mag1);
    $mag2 = sqrt($mag2);

    if ($mag1 == 0 || $mag2 == 0) return 0;

    return $dot_product / ($mag1 * $mag2);
}

function generate_index_key($ticker, $forms, $start_date, $end_date, $selected_filings = null) {
    $forms_str = implode('_', $forms);

    // If specific filings are selected, include them in the cache key
    if (!empty($selected_filings) && is_array($selected_filings)) {
        // Sort to ensure consistent cache keys
        sort($selected_filings);
        $selected_str = implode('_', $selected_filings);
        return md5("{$ticker}_{$forms_str}_{$start_date}_{$end_date}_{$selected_str}");
    }

    // Otherwise, use the general cache key (all filings in range)
    return md5("{$ticker}_{$forms_str}_{$start_date}_{$end_date}");
}

function index_exists($key) {
    return file_exists(INDEX_DIR . "/{$key}.json");
}

// ============================================================================
// AI CLIENTS
// ============================================================================

class EmbeddingsClient {
    private $api_key;
    private $model;
    private $api_url;

    public function __construct($api_key, $model, $base_url) {
        $this->api_key = $api_key;
        $this->model = $model;
        $this->api_url = rtrim($base_url, '/') . '/embeddings';
    }

    public function embed_text($text) {
        return $this->embed_batch([$text])[0];
    }

    public function embed_batch($texts) {
        $payload = json_encode([
            'model' => $this->model,
            'input' => $texts
        ]);

        $headers = [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $this->api_key
        ];

        $response = make_request($this->api_url, 'POST', $headers, $payload, 'LLM_PROXY');

        if ($response['code'] !== 200) {
            throw new Exception("Embedding API error: HTTP " . $response['code']);
        }

        $data = json_decode($response['body'], true);

        if (!isset($data['data'])) {
            throw new Exception("Invalid embedding response format");
        }

        $embeddings = [];
        foreach ($data['data'] as $item) {
            $embeddings[] = $item['embedding'];
        }

        return $embeddings;
    }
}

class LLMClient {
    private $api_key;
    private $model;
    private $api_url;

    public function __construct($api_key, $model, $base_url) {
        $this->api_key = $api_key;
        $this->model = $model;
        $this->api_url = rtrim($base_url, '/') . '/chat/completions';
    }

    public function chat($messages, $temperature = 0.1) {
        // OpenAI-compatible chat completions request. LLM_MAX_TOKENS caps the length of the reply.
        $payload = json_encode([
            'model' => $this->model,
            'max_tokens' => (int)env_value('LLM_MAX_TOKENS', 4000),
            'temperature' => $temperature,
            'messages' => $messages
        ]);

        $headers = [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $this->api_key
        ];

        file_put_contents(DATA_DIR . '/debug.log', "[" . date('Y-m-d H:i:s') . "] LLM request to {$this->api_url} with model {$this->model}\n", FILE_APPEND);

        $response = make_request($this->api_url, 'POST', $headers, $payload, 'LLM_PROXY');

        if ($response['code'] !== 200) {
            $error_body = $response['body'];
            error_log("LLM API error (HTTP {$response['code']}): " . substr($error_body, 0, 500));
            file_put_contents(DATA_DIR . '/debug.log', "[" . date('Y-m-d H:i:s') . "] LLM API error (HTTP {$response['code']}): " . substr($error_body, 0, 500) . "\n", FILE_APPEND);

            $error_data = json_decode($error_body, true);
            if ($error_data && isset($error_data['error']['message'])) {
                throw new Exception("LLM API error: " . $error_data['error']['message']);
            }

            throw new Exception("LLM API error: HTTP " . $response['code']);
        }

        $data = json_decode($response['body'], true);

        // Accept the common reply shapes: chat completions, or a content-block list
        if (isset($data['choices'][0]['message']['content'])) {
            return $data['choices'][0]['message']['content'];
        } elseif (isset($data['content'][0]['text'])) {
            return $data['content'][0]['text'];
        } else {
            error_log("Invalid LLM response format");
            file_put_contents(DATA_DIR . '/debug.log', "[" . date('Y-m-d H:i:s') . "] Invalid LLM response (no content field)\n", FILE_APPEND);
            throw new Exception("Invalid LLM response format");
        }
    }
}

class SimpleVectorStore {
    private $documents = [];
    private $embeddings = [];
    private $metadata = [];

    public function add_documents($texts, $embeddings_list, $metadata_list = null) {
        foreach ($texts as $i => $text) {
            $this->documents[] = $text;
            $this->embeddings[] = $embeddings_list[$i];
            $this->metadata[] = $metadata_list ? $metadata_list[$i] : [];
        }
    }

    public function similarity_search($query_embedding, $k = 5) {
        $similarities = [];

        foreach ($this->embeddings as $i => $doc_embedding) {
            $sim = cosine_similarity($query_embedding, $doc_embedding);
            $similarities[] = [
                'index' => $i,
                'similarity' => $sim,
                'text' => $this->documents[$i],
                'metadata' => $this->metadata[$i]
            ];
        }

        usort($similarities, function($a, $b) {
            return $b['similarity'] <=> $a['similarity'];
        });

        return array_slice($similarities, 0, $k);
    }

    public function save($filepath) {
        $data = [
            'documents' => $this->documents,
            'embeddings' => $this->embeddings,
            'metadata' => $this->metadata
        ];
        file_put_contents($filepath, json_encode($data));
    }

    public static function load($filepath) {
        $data = json_decode(file_get_contents($filepath), true);
        $store = new self();
        $store->documents = $data['documents'];
        $store->embeddings = $data['embeddings'];
        $store->metadata = $data['metadata'] ?? [];
        return $store;
    }

    public function get_document_count() {
        return count($this->documents);
    }
}

// ============================================================================
// SEC EDGAR FUNCTIONS
// ============================================================================

function get_company_cik($ticker) {
    // Use the modern JSON API like the Python version
    $url = "https://www.sec.gov/files/company_tickers.json";

    try {
        $response = make_request($url);

        if ($response['code'] !== 200) {
            error_log("CIK lookup: Failed to fetch company tickers JSON (HTTP {$response['code']})");
            return null;
        }

        $data = json_decode($response['body'], true);

        if (!$data) {
            error_log("CIK lookup: Failed to parse company tickers JSON");
            return null;
        }

        $ticker = strtoupper(trim($ticker));

        // Search for matching ticker
        foreach ($data as $entry) {
            if (isset($entry['ticker']) && strtoupper($entry['ticker']) === $ticker) {
                $cik = str_pad($entry['cik_str'], 10, '0', STR_PAD_LEFT);
                $company_name = $entry['title'];

                return ['cik' => $cik, 'name' => $company_name];
            }
        }

        error_log("CIK lookup: Ticker '$ticker' not found in SEC database");
        return null;

    } catch (Exception $e) {
        error_log("CIK lookup error: " . $e->getMessage());
        return null;
    }
}

function get_available_form_types_multi($tickers_input) {
    // Handle multiple tickers - aggregate form types across all companies
    $tickers = array_map('trim', array_filter(explode(',', strtoupper($tickers_input))));

    if (empty($tickers)) {
        return ['forms' => [
            ['value' => '10-K', 'label' => '10-K', 'selected' => true],
            ['value' => '10-Q', 'label' => '10-Q', 'selected' => false],
            ['value' => '8-K', 'label' => '8-K', 'selected' => false]
        ]];
    }

    // Collect form types from each company
    $form_companies = []; // form_type => [company names]
    $form_counts = [];    // form_type => total count across all companies

    foreach ($tickers as $ticker) {
        $result = get_available_form_types($ticker);

        if (isset($result['forms']) && !empty($result['forms'])) {
            foreach ($result['forms'] as $form) {
                $form_type = $form['value'];

                // Extract count from label like "10-K [5]"
                if (preg_match('/\[(\d+)\]/', $form['label'], $matches)) {
                    $count = (int)$matches[1];
                } else {
                    $count = 1;
                }

                // Track which companies have this form type
                if (!isset($form_companies[$form_type])) {
                    $form_companies[$form_type] = [];
                    $form_counts[$form_type] = 0;
                }

                $form_companies[$form_type][] = $ticker;
                $form_counts[$form_type] += $count;
            }
        }
    }

    if (empty($form_companies)) {
        return ['forms' => []];
    }

    // Sort by total count descending
    arsort($form_counts);

    // Build result with company indicators
    $forms = [];
    $auto_selected = false;

    // Priority forms for auto-selection
    $priority_forms = ['10-K', '10-Q', '8-K', '20-F', '6-K', 'DEF 14A', 'F-1'];

    foreach ($form_counts as $form_type => $total_count) {
        $companies = $form_companies[$form_type];
        $num_companies = count($companies);

        // Build label showing form type, total count, and which companies
        if (count($tickers) > 1) {
            $company_list = implode(', ', array_slice($companies, 0, 3));
            if ($num_companies > 3) {
                $company_list .= ", +". ($num_companies - 3);
            }
            $label = "{$form_type} [{$total_count}] ({$company_list})";
        } else {
            $label = "{$form_type} [{$total_count}]";
        }

        $is_priority = in_array($form_type, $priority_forms);
        $selected = false;

        // Auto-select first priority form
        if (!$auto_selected && $is_priority) {
            $selected = true;
            $auto_selected = true;
        }

        $forms[] = [
            'value' => $form_type,
            'label' => $label,
            'selected' => $selected,
            'companies' => $companies,
            'total_count' => $total_count
        ];
    }

    return ['forms' => $forms];
}

function get_available_form_types($ticker) {
    if (empty($ticker)) {
        return ['forms' => [
            ['value' => '10-K', 'label' => '10-K', 'selected' => true],
            ['value' => '10-Q', 'label' => '10-Q', 'selected' => false],
            ['value' => '8-K', 'label' => '8-K', 'selected' => false],
            ['value' => 'DEF 14A', 'label' => 'DEF 14A', 'selected' => false],
            ['value' => 'S-1', 'label' => 'S-1', 'selected' => false]
        ]];
    }

    $ticker = strtoupper(trim($ticker));

    // Get CIK
    $company_info = get_company_cik($ticker);
    if (!$company_info) {
        error_log("get_available_form_types: Could not find CIK for ticker: $ticker");
        return [
            'error' => "Ticker symbol '$ticker' not found in SEC database. Please verify the ticker symbol.",
            'forms' => [
                ['value' => '10-K', 'label' => '10-K', 'selected' => false],
                ['value' => '10-Q', 'label' => '10-Q', 'selected' => false],
                ['value' => '8-K', 'label' => '8-K', 'selected' => false],
                ['value' => '20-F', 'label' => '20-F', 'selected' => false],
                ['value' => 'F-1', 'label' => 'F-1', 'selected' => false]
            ]
        ];
    }

    $cik = $company_info['cik'];

    // Fetch all recent filings to see what form types exist
    $url = "https://www.sec.gov/cgi-bin/browse-edgar?action=getcompany&CIK={$cik}&type=&dateb=&owner=exclude&output=xml&count=100";

    try {
        $response = make_request($url);
        if ($response['code'] !== 200) {
            error_log("get_available_form_types: HTTP error {$response['code']} for CIK: $cik");
            return [
                'error' => "Failed to fetch filings (HTTP {$response['code']})",
                'forms' => [
                    ['value' => '10-K', 'label' => '10-K', 'selected' => false],
                    ['value' => '10-Q', 'label' => '10-Q', 'selected' => false],
                    ['value' => '8-K', 'label' => '8-K', 'selected' => false]
                ]
            ];
        }

        $xml = @simplexml_load_string($response['body']);
        if ($xml === false) {
            error_log("get_available_form_types: XML parse failed for CIK: $cik");
            return [
                'error' => "Failed to parse SEC response",
                'forms' => [
                    ['value' => '10-K', 'label' => '10-K', 'selected' => false],
                    ['value' => '10-Q', 'label' => '10-Q', 'selected' => false],
                    ['value' => '8-K', 'label' => '8-K', 'selected' => false]
                ]
            ];
        }

        // Check if we have results
        if (!isset($xml->results) || !isset($xml->results->filing)) {
            error_log("get_available_form_types: No filings found for CIK: $cik");
            return [
                'error' => "No filings found for this company",
                'forms' => []
            ];
        }

        // Count form types
        $form_counts = [];
        foreach ($xml->results->filing as $filing) {
            $form_type = (string)$filing->type;
            if ($form_type) {
                if (!isset($form_counts[$form_type])) {
                    $form_counts[$form_type] = 0;
                }
                $form_counts[$form_type]++;
            }
        }

        // Sort by count descending
        arsort($form_counts);

        // Take top 15 form types
        $form_counts = array_slice($form_counts, 0, 15, true);

        // Format as choices with counts
        $forms = [];

        // Common US forms
        $us_common_forms = ['10-K', '10-Q', '8-K', 'DEF 14A', 'S-1'];

        // Common foreign/international forms
        $foreign_common_forms = ['20-F', '6-K', 'F-1', 'F-3', 'F-4'];

        // All priority forms
        $priority_forms = array_merge($us_common_forms, $foreign_common_forms);

        $auto_selected = false;

        foreach ($form_counts as $form_type => $count) {
            $is_priority = in_array($form_type, $priority_forms);
            $selected = false;

            // Auto-select the first priority form type found (or the most common if no priority forms)
            if (!$auto_selected) {
                if ($is_priority || count($forms) === 0) {
                    $selected = true;
                    $auto_selected = true;
                }
            }

            $forms[] = [
                'value' => $form_type,
                'label' => "{$form_type} [{$count}]",
                'selected' => $selected
            ];
        }

        return ['forms' => $forms];

    } catch (Exception $e) {
        error_log("Form types fetch error: " . $e->getMessage());
        return ['forms' => [
            ['value' => '10-K', 'label' => '10-K', 'selected' => false],
            ['value' => '10-Q', 'label' => '10-Q', 'selected' => false],
            ['value' => '8-K', 'label' => '8-K', 'selected' => false]
        ]];
    }
}

function get_available_filings_list($ticker, $form_types, $start_date, $end_date) {
    $company_info = get_company_cik($ticker);
    if (!$company_info) {
        return ['error' => 'Could not find company with ticker: ' . $ticker];
    }

    $cik = $company_info['cik'];
    $all_filings = [];

    foreach ($form_types as $form_type) {
        $url = "https://www.sec.gov/cgi-bin/browse-edgar?action=getcompany&CIK={$cik}&type={$form_type}&dateb=&owner=exclude&output=xml&count=100";

        try {
            $response = make_request($url);
            if ($response['code'] !== 200) continue;

            $xml = @simplexml_load_string($response['body']);
            if ($xml === false) continue;

            foreach ($xml->results->filing as $filing) {
                $filing_date = (string)$filing->dateFiled;

                if ($filing_date >= $start_date && $filing_date <= $end_date) {
                    $filing_id = md5($filing_date . (string)$filing->type);
                    $all_filings[] = [
                        'id' => $filing_id,
                        'label' => (string)$filing->type . ' - ' . $filing_date,
                        'type' => (string)$filing->type,
                        'date' => $filing_date,
                        'url' => (string)$filing->filingHREF
                    ];
                }
            }

            usleep(200000); // Rate limiting
        } catch (Exception $e) {
            error_log("Filing fetch error: " . $e->getMessage());
        }
    }

    return ['filings' => $all_filings];
}

function normalize_sec_href($href) {
    /**
     * EDGAR's index pages link the main document through its inline-XBRL viewer ("/ix?doc=/Archives/..."), which returns a ~6 KB
     * wrapper page instead of the filing. Return the real document path.
     */
    if (preg_match('#/ix\?doc=(/Archives/[^&\s]+)#', $href, $m)) {
        return $m[1];
    }
    return $href;
}

function find_main_document_from_index($index_html, $index_url, $form_type) {
    /**
     * Find the main filing document from an index page
     *
     * @param string $index_html HTML content of index page
     * @param string $index_url URL of the index page
     * @param string $form_type Form type (10-K, 10-Q, etc.)
     * @return string|null URL of main document
     */
    $dom = new DOMDocument();
    @$dom->loadHTML($index_html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);

    // Look for table with document list
    $rows = $xpath->query('//table//tr');

    $base_url = dirname($index_url);

    foreach ($rows as $row) {
        $cells = $xpath->query('.//td', $row);
        if ($cells->length >= 3) {
            // Check type column (usually 3rd or 4th column)
            $type_text = '';
            $doc_link = '';

            foreach ($cells as $i => $cell) {
                $text = trim($cell->textContent);

                // Look for form type
                if (stripos($text, $form_type) !== false && stripos($text, 'EX-') === false) {
                    $type_text = $text;
                }

                // Look for document link
                $links = $xpath->query('.//a', $cell);
                if ($links->length > 0) {
                    $href = normalize_sec_href($links->item(0)->getAttribute('href'));
                    if (preg_match('/\.(htm|html)$/i', $href) && stripos($href, 'index') === false) {
                        $doc_link = $href;
                    }
                }
            }

            // If we found a row with the form type and a document link, use it
            if ($type_text && $doc_link) {
                // Construct full URL
                if (strpos($doc_link, 'http') === 0) {
                    return $doc_link;
                } elseif (strpos($doc_link, '/') === 0) {
                    return 'https://www.sec.gov' . $doc_link;
                } else {
                    return $base_url . '/' . $doc_link;
                }
            }
        }
    }

    // Fallback: look for first non-exhibit HTML file
    $links = $xpath->query('//a[@href]');
    foreach ($links as $link) {
        $href = normalize_sec_href($link->getAttribute('href'));
        if (preg_match('/\.(htm|html)$/i', $href) &&
            stripos($href, 'index') === false &&
            stripos($href, 'ex-') === false &&
            stripos($href, 'ex') !== 0) {

            if (strpos($href, 'http') === 0) {
                return $href;
            } elseif (strpos($href, '/') === 0) {
                return 'https://www.sec.gov' . $href;
            } else {
                return $base_url . '/' . $href;
            }
        }
    }

    return null;
}

function extract_filing_text($filing_url, $form_type, $filing_date, $use_enhanced = true) {
    /**
     * Extract text from SEC filing with optional enhanced extraction
     *
     * @param string $filing_url URL to the filing
     * @param string $form_type Form type (10-K, 10-Q, etc.)
     * @param string $filing_date Filing date
     * @param bool $use_enhanced Use enhanced extraction (XBRL, tables, etc.)
     * @return string|null Extracted text or null on failure
     */
    $debug_log = DATA_DIR . '/debug.log';

    try {
        // Try HTML version first for enhanced extraction
        if ($use_enhanced) {
            // If this is an index page, find the main document
            $main_doc_url = $filing_url;
            $index_html = null;  // Save index HTML for exhibit extraction

            if (strpos($filing_url, '-index.htm') !== false) {
                file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Index page detected, finding main document...\n", FILE_APPEND);

                // Download index to find main document
                $index_response = make_request($filing_url);
                if ($index_response['code'] === 200) {
                    $index_html = $index_response['body'];  // SAVE index HTML for exhibit links
                    $main_doc_url = find_main_document_from_index($index_html, $filing_url, $form_type);
                    if ($main_doc_url) {
                        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Found main document: " . basename($main_doc_url) . "\n", FILE_APPEND);
                    }
                }
            }

            // Download main document
            $response = make_request($main_doc_url);

            if ($response['code'] === 200) {
                $html_content = $response['body'];
                $content_size = strlen($html_content);
                file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Downloaded main document: " . number_format($content_size) . " bytes\n", FILE_APPEND);

                // Use enhanced extraction
                require_once __DIR__ . '/extraction_enhanced.php';

                // Determine if quick mode based on form type
                // Use quick mode ONLY for insider trading forms (3, 4, 5)
                // 8-K often has critical Exhibit 99.1 attachments (press releases, presentations)
                $quick_mode = in_array($form_type, ['3', '4', '5']);

                // If main doc is small (<10KB), it may just be a cover page
                // Still run enhanced extraction to get exhibits (especially for 8-K)
                if ($content_size < 10000) {
                    file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   WARNING: Main document is small, but will extract exhibits\n", FILE_APPEND);
                }

                // Pass filing URL and form type for PDF extraction
                // Pass index HTML for finding exhibits (if available)
                $extracted_text = extract_text_from_html_enhanced($html_content, $quick_mode, $filing_url, $form_type, $index_html);

                // If extraction returned very little text AND main doc was small, fall back to .txt
                if (strlen($extracted_text) < 1000 && $content_size < 10000) {
                    file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Enhanced extraction returned minimal text, trying .txt fallback\n", FILE_APPEND);
                    // Fall through to .txt extraction below
                } else {
                    // Add header
                    $header = "=== {$form_type} filed on {$filing_date} ===\n\n";

                    return $header . $extracted_text;
                }
            }
        }

        // Fallback to basic .txt extraction
        $doc_url = str_replace('-index.htm', '.txt', $filing_url);

        $response = make_request($doc_url);

        if ($response['code'] !== 200) {
            return null;
        }

        $content = $response['body'];

        if (preg_match('/<DOCUMENT>(.*?)<\/DOCUMENT>/s', $content, $matches)) {
            $content = $matches[1];
        }

        $content = strip_tags($content);
        $content = clean_text($content);

        $header = "=== {$form_type} filed on {$filing_date} ===\n\n";

        return $header . $content;

    } catch (Exception $e) {
        error_log("Text extraction error: " . $e->getMessage());
        return null;
    }
}

// ============================================================================
// AJAX HANDLERS
// ============================================================================

function setup_ai_clients() {
    $key = env_value('LLM_API_KEY');
    $base = env_value('LLM_BASE_URL');
    $model = env_value('LLM_MODEL');
    $embed_model = env_value('EMBED_MODEL');
    $embed_base = env_value('EMBED_BASE_URL', $base);
    $embed_key = env_value('EMBED_API_KEY', $key);

    $missing = [];
    foreach (['LLM_API_KEY' => $key, 'LLM_BASE_URL' => $base, 'LLM_MODEL' => $model, 'EMBED_MODEL' => $embed_model] as $name => $value) {
        if (!$value) {
            $missing[] = $name;
        }
    }
    if ($missing) {
        throw new Exception("Not configured: set " . implode(', ', $missing) . " in .env (see .env.example).");
    }

    return [new LLMClient($key, $model, $base), new EmbeddingsClient($embed_key, $embed_model, $embed_base)];
}

function load_filings_ajax($ticker, $form_types, $start_date, $end_date, $selected_filings) {
    $debug_log = DATA_DIR . '/debug.log';

    try {
        update_progress(5, 'Starting...', 'Initializing AI clients');
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Starting load_filings_ajax for $ticker\n", FILE_APPEND);

        list($llm, $embeddings) = setup_ai_clients();
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] AI clients initialized\n", FILE_APPEND);

        // Generate cache key including selected filings if provided
        $index_key = generate_index_key($ticker, $form_types, $start_date, $end_date, $selected_filings);

        // Log if specific filings were selected
        if (!empty($selected_filings)) {
            file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Selected specific filings: " . count($selected_filings) . " filing(s)\n", FILE_APPEND);
        }

        // Check cache
        if (FEATURES['enable_cache'] && index_exists($index_key)) {
            update_progress(100, 'Loading from cache', 'Cache hit!');
            file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Loading from cache: $index_key\n", FILE_APPEND);
            $vector_store = SimpleVectorStore::load(INDEX_DIR . "/{$index_key}.json");

            // Load metadata
            $meta_file = INDEX_DIR . "/{$index_key}_meta.json";
            $meta = file_exists($meta_file) ? json_decode(file_get_contents($meta_file), true) : [];

            session_resume();
            $_SESSION['vector_store_key'] = $index_key;
            $_SESSION['company_name'] = $meta['company_name'] ?? $ticker;
            $_SESSION['filing_info'] = $meta['filing_info'] ?? implode(', ', $form_types);

            return [
                'success' => true,
                'message' => 'Loaded from cache!',
                'company' => $_SESSION['company_name'],
                'filing_info' => $_SESSION['filing_info'],
                'num_docs' => $vector_store->get_document_count()
            ];
        }

        // Download and process
        update_progress(10, 'Looking up company...', "Searching for $ticker");
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Looking up CIK\n", FILE_APPEND);
        $company_info = get_company_cik($ticker);
        if (!$company_info) {
            file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] ERROR: CIK not found\n", FILE_APPEND);
            return ['error' => 'Could not find company with ticker: ' . $ticker];
        }

        $cik = $company_info['cik'];
        $company_name = $company_info['name'];
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Found CIK: $cik, Name: $company_name\n", FILE_APPEND);

        update_progress(15, 'Fetching filings...', "Found: $company_name");

        // Fetch filings
        $all_text = [];
        $filing_count = 0;
        $total_size = 0;

        foreach ($form_types as $form_type) {
            file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Fetching form type: $form_type\n", FILE_APPEND);
            $url = "https://www.sec.gov/cgi-bin/browse-edgar?action=getcompany&CIK={$cik}&type={$form_type}&dateb=&owner=exclude&output=xml&count=100";

            try {
                $response = make_request($url);
                if ($response['code'] !== 200) {
                    file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] WARNING: HTTP {$response['code']} for $form_type\n", FILE_APPEND);
                    continue;
                }

                $xml = @simplexml_load_string($response['body']);
                if ($xml === false) {
                    file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] WARNING: XML parse failed for $form_type\n", FILE_APPEND);
                    continue;
                }

                foreach ($xml->results->filing as $filing) {
                    // Check filing count limit
                    if ($filing_count >= LIMITS['max_filings_per_company']) {
                        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Reached max filing limit (" . LIMITS['max_filings_per_company'] . ")\n", FILE_APPEND);
                        break 2; // Break out of both loops
                    }

                    $filing_date = (string)$filing->dateFiled;
                    $filing_type = (string)$filing->type;

                    // If specific filings are selected, check if this filing matches
                    if (!empty($selected_filings)) {
                        $filing_id = md5($filing_date . $filing_type);
                        if (!in_array($filing_id, $selected_filings)) {
                            // Skip this filing - not in the selected list
                            continue;
                        }
                    }

                    if ($filing_date >= $start_date && $filing_date <= $end_date) {
                        $filing_count++;
                        $progress_pct = 20 + (($filing_count / max(1, count($selected_filings ?: [10]))) * 30);
                        update_progress($progress_pct, 'Extracting filings...', "Processing filing $filing_count: $form_type - $filing_date");
                        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Extracting filing $filing_count: $form_type - $filing_date\n", FILE_APPEND);

                        $use_enhanced = FEATURES['enable_enhanced_extraction'];
                        $text = extract_filing_text((string)$filing->filingHREF, $filing_type, $filing_date, $use_enhanced);
                        if ($text) {
                            $text_size = strlen($text);
                            $text_size_mb = $text_size / 1024 / 1024;

                            // Check individual filing size
                            if ($text_size_mb > LIMITS['max_filing_size_mb']) {
                                file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] WARNING: Filing too large (" . number_format($text_size_mb, 2) . " MB), skipping\n", FILE_APPEND);
                                continue;
                            }

                            // Check total size
                            $total_size += $text_size;
                            $total_size_mb = $total_size / 1024 / 1024;

                            if ($total_size_mb > LIMITS['max_total_text_mb']) {
                                file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] WARNING: Total text size limit reached (" . number_format($total_size_mb, 2) . " MB)\n", FILE_APPEND);
                                break 2; // Break out of both loops
                            }

                            file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Extracted " . number_format($text_size) . " bytes (total: " . number_format($total_size_mb, 2) . " MB)\n", FILE_APPEND);
                            $all_text[] = $text;
                        }
                    }
                }

                usleep(200000); // Rate limiting
            } catch (Exception $e) {
                $error_msg = "Filing processing error: " . $e->getMessage();
                error_log($error_msg);
                file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] ERROR: $error_msg\n", FILE_APPEND);
            }
        }

        if (empty($all_text)) {
            file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] ERROR: No filings found\n", FILE_APPEND);
            return ['error' => 'No filings found or failed to extract text'];
        }

        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Combining text from " . count($all_text) . " filings\n", FILE_APPEND);
        $combined_text = implode("\n\n", $all_text);
        $combined_size = strlen($combined_text);
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Combined text size: " . number_format($combined_size) . " bytes\n", FILE_APPEND);

        // Warn if text is very large (>5MB) - will take long time to process
        if ($combined_size > 5000000) {
            $size_mb = number_format($combined_size / 1024 / 1024, 1);
            file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] WARNING: Large filing ({$size_mb} MB) - processing may take 5-10 minutes\n", FILE_APPEND);
        }

        // Chunk text
        update_progress(55, 'Chunking text...', number_format($combined_size) . ' bytes total');
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Chunking text...\n", FILE_APPEND);
        $chunks = chunk_text($combined_text, 2000, 300);
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Created " . count($chunks) . " chunks\n", FILE_APPEND);

        // Generate embeddings
        update_progress(60, 'Generating embeddings...', count($chunks) . ' chunks to process');
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Generating embeddings...\n", FILE_APPEND);

        // Larger batch size for better performance
        $batch_size = 50;
        $all_embeddings = [];

        for ($i = 0; $i < count($chunks); $i += $batch_size) {
            $batch_num = (int)($i / $batch_size) + 1;
            $total_batches = (int)(count($chunks) / $batch_size) + 1;
            $embed_progress = 60 + (($batch_num / $total_batches) * 35);
            update_progress($embed_progress, 'Generating embeddings...', "Batch $batch_num/$total_batches");
            file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Processing embedding batch $batch_num/$total_batches\n", FILE_APPEND);

            $batch = array_slice($chunks, $i, $batch_size);
            $batch_embeddings = $embeddings->embed_batch($batch);
            $all_embeddings = array_merge($all_embeddings, $batch_embeddings);
        }

        update_progress(96, 'Creating vector store...', 'Indexing ' . count($chunks) . ' chunks');
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Creating vector store...\n", FILE_APPEND);
        // Create vector store
        $vector_store = new SimpleVectorStore();
        $vector_store->add_documents($chunks, $all_embeddings);

        // Save to cache
        update_progress(98, 'Saving to cache...', 'Writing index to disk');
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Saving to cache...\n", FILE_APPEND);
        $vector_store->save(INDEX_DIR . "/{$index_key}.json");

        // Save metadata
        $filing_info_str = implode(', ', $form_types) . " ({$start_date} to {$end_date})";
        if (!empty($selected_filings)) {
            $filing_info_str .= " [" . count($selected_filings) . " specific filing(s)]";
        }

        $meta = [
            'company_name' => $company_name,
            'filing_info' => $filing_info_str,
            'ticker' => $ticker,
            'forms' => $form_types,
            'date_range' => "{$start_date} to {$end_date}",
            'num_docs' => count($chunks),
            'num_filings' => count($all_text),
            'selected_filings' => $selected_filings,
            'created' => date('Y-m-d H:i:s')
        ];
        file_put_contents(INDEX_DIR . "/{$index_key}_meta.json", json_encode($meta));

        session_resume();
        $_SESSION['vector_store_key'] = $index_key;
        $_SESSION['company_name'] = $company_name;
        $_SESSION['filing_info'] = $meta['filing_info'];

        update_progress(100, 'Complete!', 'Ready to answer questions');
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] SUCCESS: Completed processing\n", FILE_APPEND);

        return [
            'success' => true,
            'message' => 'Successfully loaded and processed filings!',
            'company' => $company_name,
            'filing_info' => $meta['filing_info'],
            'num_docs' => count($chunks)
        ];

    } catch (Exception $e) {
        $error_msg = "FATAL ERROR in load_filings_ajax: " . $e->getMessage() . "\n" . $e->getTraceAsString(); // logged only
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] $error_msg\n", FILE_APPEND);
        error_log($error_msg);
        return ['error' => 'Processing failed: ' . $e->getMessage()];
    }
}

// Multi-search: ask the model for 2-4 focused search queries (one per period, line item or filing the answer depends on).
function plan_search_queries($llm, $question) {
    $prompt = "A user asked a question about SEC filings. The search tool finds passages by similarity to a short query, so a question that needs several figures (different periods, line items or filings) is better answered by several focused searches.\n"
        . "Question: {$question}\n"
        . "Write 2 to 4 short search queries (each under 25 words) that together retrieve everything needed to answer: one per figure, period or line item the answer depends on, using the wording the filing would use (statement names, line-item names, years). Reply with a JSON list of strings only.";
    try {
        $reply = $llm->chat([
            ['role' => 'system', 'content' => 'You plan searches.'],
            ['role' => 'user', 'content' => $prompt]
        ]);
        if (preg_match('/\[.*\]/s', $reply, $m)) {
            $list = json_decode($m[0], true);
            if (is_array($list)) {
                $out = [];
                foreach ($list as $x) {
                    $x = trim((string)$x);
                    if ($x !== '' && mb_strlen($x) <= 300) {
                        $out[] = $x;
                    }
                }
                return array_slice($out, 0, 4);
            }
        }
    } catch (Exception $e) {
        error_log('plan_search_queries: ' . $e->getMessage());
    }
    return [];
}

// Retrieve for the question and each planned query in turn (round robin) until $total distinct chunks.
function multi_search($vector_store, $embeddings, $question_embedding, $queries, $total) {
    $lists = [$vector_store->similarity_search($question_embedding, $total)];
    if ($queries) {
        foreach ($embeddings->embed_batch($queries) as $emb) {
            $lists[] = $vector_store->similarity_search($emb, $total);
        }
    }
    $seen = [];
    $out = [];
    for ($depth = 0; $depth < $total && count($out) < $total; $depth++) {
        foreach ($lists as $lst) {
            if (!isset($lst[$depth])) {
                continue;
            }
            $r = $lst[$depth];
            if (!isset($seen[$r['index']])) {
                $seen[$r['index']] = true;
                $out[] = $r;
                if (count($out) >= $total) {
                    break;
                }
            }
        }
    }
    return $out;
}

function ask_question_ajax($question, $num_chunks, $keywords, $show_chunks, $multi = true) {
    $debug_log = DATA_DIR . '/debug.log';

    try {
        update_progress(5, 'Analyzing question...', 'Initializing');
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Starting ask_question_ajax\n", FILE_APPEND);
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Question: $question\n", FILE_APPEND);

        if (!$_SESSION['vector_store_key']) {
            return ['error' => 'No filings loaded. Please load filings first.'];
        }

        update_progress(15, 'Loading filing data...', 'Loading vector store');
        list($llm, $embeddings) = setup_ai_clients();
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] AI clients initialized\n", FILE_APPEND);

        $vector_store = SimpleVectorStore::load(INDEX_DIR . "/{$_SESSION['vector_store_key']}.json");
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Vector store loaded\n", FILE_APPEND);

        // Embed question
        update_progress(30, 'Processing question...', 'Converting question to vector embedding');
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Embedding question...\n", FILE_APPEND);
        $query_embedding = $embeddings->embed_text($question);
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Question embedded (dimension: " . count($query_embedding) . ")\n", FILE_APPEND);

        // Find similar chunks
        update_progress(50, 'Searching filings...', "Finding top $num_chunks relevant sections");
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Searching for $num_chunks similar chunks...\n", FILE_APPEND);
        $search_queries = [];
        if ($multi) {
            update_progress(40, 'Planning searches...', 'Splitting the question into focused searches');
            $search_queries = plan_search_queries($llm, $question);
            update_progress(50, 'Searching filings...', "Finding top $num_chunks relevant sections across " . (count($search_queries) + 1) . ' searches');
            $results = multi_search($vector_store, $embeddings, $query_embedding, $search_queries, $num_chunks);
        } else {
            $results = $vector_store->similarity_search($query_embedding, $num_chunks);
        }
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Found " . count($results) . " chunks\n", FILE_APPEND);

        // Build context - use full chunks, not just preview
        update_progress(65, 'Building context...', 'Found ' . count($results) . ' relevant sections');
        $context_parts = [];
        $total_context_length = 0;
        foreach ($results as $i => $result) {
            // Limit each chunk to avoid token overflow
            $chunk_text = mb_substr($result['text'], 0, 2000);
            $context_parts[] = "[" . ($i + 1) . "] " . $chunk_text;
            $total_context_length += strlen($chunk_text);
        }
        $context = implode("\n\n", $context_parts);

        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Context built: " . number_format($total_context_length) . " bytes\n", FILE_APPEND);

        // Estimate tokens (rough: 4 chars = 1 token)
        $estimated_tokens = $total_context_length / 4;
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Estimated context tokens: " . number_format($estimated_tokens) . "\n", FILE_APPEND);

        // If context is too large (>30k tokens), reduce it
        if ($estimated_tokens > 30000) {
            file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] WARNING: Context too large, truncating...\n", FILE_APPEND);
            $context = mb_substr($context, 0, 100000); // ~25k tokens
        }

        // Create prompt
        $messages = [
            [
                'role' => 'system',
                'content' => 'You are a financial analyst expert at analyzing SEC filings. Provide detailed, accurate answers based on the provided context.'
            ],
            [
                'role' => 'user',
                'content' => "Context from SEC filings:\n\n{$context}\n\nQuestion: {$question}\n\nPlease provide a comprehensive answer based on the context above."
            ]
        ];

        update_progress(75, 'Generating answer...', 'Querying AI with ' . number_format($estimated_tokens) . ' tokens of context');
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Sending request to LLM...\n", FILE_APPEND);

        // Get answer
        $answer = $llm->chat($messages);

        update_progress(95, 'Finalizing...', 'Processing response');
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Received answer (" . strlen($answer) . " bytes)\n", FILE_APPEND);

        // Estimate cost (rough approximation)
        $input_tokens = $total_context_length / 4;
        $output_tokens = strlen($answer) / 4;
        $cost = ($input_tokens * COST_PER_INPUT_TOKEN) + ($output_tokens * COST_PER_OUTPUT_TOKEN); // rough estimate; set the rates for your model in .env
        if ($search_queries) {
            $cost += (300 * COST_PER_INPUT_TOKEN) + (80 * COST_PER_OUTPUT_TOKEN); // planning call
        }

        session_resume();
        $_SESSION['total_cost'] += $cost;

        // Add to history
        $_SESSION['qa_history'][] = [
            'question' => $question,
            'answer' => $answer,
            'company' => $_SESSION['company_name'],
            'filing_info' => $_SESSION['filing_info']
        ];

        $response = [
            'answer' => $answer,
            'history' => $_SESSION['qa_history'],
            'total_cost' => $_SESSION['total_cost'],
            'search_queries' => $search_queries
        ];

        if ($show_chunks) {
            $chunks_text = '';
            foreach ($results as $i => $result) {
                $chunks_text .= "\n--- Chunk " . ($i + 1) . " (similarity: " . number_format($result['similarity'], 4) . ") ---\n";
                $chunks_text .= $result['text'] . "\n";
            }
            $response['chunks'] = $chunks_text;
        }

        update_progress(100, 'Complete!', 'Answer ready');
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] ask_question_ajax completed successfully\n", FILE_APPEND);

        return $response;

    } catch (Exception $e) {
        $error_msg = "ERROR in ask_question_ajax: " . $e->getMessage() . "\n" . $e->getTraceAsString();
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] $error_msg\n", FILE_APPEND);
        error_log($error_msg);
        return ['error' => $e->getMessage()];
    }
}

function download_batch_file($name) {
    // Only the batch result files this app writes (batch_qa_<timestamp>.csv, batch_summary_<timestamp>.html), by exact name.
    if (!preg_match('/^batch_(qa|summary)_[0-9]{4}-[0-9]{2}-[0-9]{2}_[0-9]{2}-[0-9]{2}-[0-9]{2}\.(csv|html)$/', $name)) {
        http_response_code(404);
        echo 'Not found';
        return;
    }
    $path = DATA_DIR . '/' . $name;
    if (!is_file($path)) {
        http_response_code(404);
        echo 'Not found';
        return;
    }
    if (substr($name, -4) === '.csv') {
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="' . $name . '"');
    } else {
        header('Content-Type: text/html; charset=UTF-8');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'");
    }
    header('X-Content-Type-Options: nosniff');
    readfile($path);
}

function export_qa_csv() {
    $timestamp = date('Y-m-d_H-i-s');
    $filename = "qa_results_{$timestamp}.csv";

    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $output = fopen('php://output', 'w');
    fputcsv($output, ['Company', 'Filing Info', 'Question', 'Answer']);

    foreach ($_SESSION['qa_history'] as $qa) {
        fputcsv($output, array_map('csv_safe', [
            $qa['company'],
            $qa['filing_info'],
            $qa['question'],
            $qa['answer']
        ]));
    }

    fclose($output);
}

function get_cached_indexes_info() {
    $files = glob(INDEX_DIR . '/*_meta.json');

    $caches = [];

    foreach ($files as $file) {
        $meta = json_decode(file_get_contents($file), true);
        $json_file = str_replace('_meta.json', '.json', $file);

        $caches[] = [
            'ticker' => $meta['ticker'] ?? 'Unknown',
            'forms' => is_array($meta['forms']) ? implode(', ', $meta['forms']) : $meta['forms'],
            'date_range' => $meta['date_range'] ?? 'N/A',
            'num_docs' => $meta['num_docs'] ?? 0,
            'size' => file_exists($json_file) ? number_format(filesize($json_file) / 1024 / 1024, 2) . ' MB' : 'N/A',
            'modified' => date('Y-m-d H:i:s', filemtime($file))
        ];
    }

    return ['caches' => $caches];
}

function generate_batch_summary($all_qa, $llm) {
    /**
     * Generate an AI summary of batch Q&A results
     */
    // Build summary prompt
    $summary_data = "Batch Q&A Analysis Results:\n\n";
    $summary_data .= "Total Q&A pairs: " . count($all_qa) . "\n\n";

    // Group by company
    $by_company = [];
    foreach ($all_qa as $qa) {
        $company = $qa[0];
        if (!isset($by_company[$company])) {
            $by_company[$company] = [];
        }
        $by_company[$company][] = $qa;
    }

    $summary_data .= "Companies analyzed: " . count($by_company) . "\n";
    foreach ($by_company as $company => $items) {
        $summary_data .= "  - $company: " . count($items) . " Q&A pairs\n";
    }

    $summary_data .= "\n";

    // Sample Q&A pairs for context (first 10)
    $sample_size = min(10, count($all_qa));
    $summary_data .= "Sample Q&A Pairs (first $sample_size):\n\n";
    for ($i = 0; $i < $sample_size; $i++) {
        $qa = $all_qa[$i];
        $summary_data .= "Company: {$qa[0]}\n";
        $summary_data .= "Filing: {$qa[2]} ({$qa[1]})\n";
        $summary_data .= "Q: {$qa[3]}\n";
        $summary_data .= "A: " . mb_substr($qa[4], 0, 300) . "...\n\n";
    }

    // Ask LLM to generate summary
    $messages = [
        ['role' => 'system', 'content' => 'You are a financial analyst creating executive summaries of SEC filing analyses.'],
        ['role' => 'user', 'content' => "Based on the following batch Q&A analysis results, create a comprehensive executive summary that highlights:\n1. Key findings across all companies\n2. Common themes and patterns\n3. Notable differences between companies\n4. Any red flags or important observations\n5. Actionable insights\n\nData:\n\n{$summary_data}\n\nProvide a well-structured summary in 300-500 words."]
    ];

    try {
        $summary = $llm->chat($messages);
        return $summary;
    } catch (Exception $e) {
        return "Summary generation failed: " . $e->getMessage();
    }
}

function create_summary_pdf($summary, $all_qa, $timestamp) {
    /**
     * Create a PDF summary document
     */
    $pdf_file = DATA_DIR . "/batch_summary_{$timestamp}.html";

    // Generate HTML version (can be converted to PDF later or viewed as-is)
    $html = "<!DOCTYPE html>
<html>
<head>
    <meta charset='UTF-8'>
    <title>Batch Q&A Analysis Summary</title>
    <style>
        body { font-family: Arial, sans-serif; margin: 40px; line-height: 1.6; }
        h1 { color: #2c3e50; border-bottom: 3px solid #667eea; padding-bottom: 10px; }
        h2 { color: #34495e; margin-top: 30px; border-bottom: 1px solid #ecf0f1; padding-bottom: 5px; }
        .meta { background: #ecf0f1; padding: 15px; border-radius: 5px; margin: 20px 0; }
        .summary { background: #f8f9fa; padding: 20px; border-left: 4px solid #667eea; margin: 20px 0; }
        table { width: 100%; border-collapse: collapse; margin: 20px 0; }
        th { background: #667eea; color: white; padding: 12px; text-align: left; }
        td { padding: 10px; border-bottom: 1px solid #ecf0f1; }
        tr:hover { background: #f8f9fa; }
        .footer { margin-top: 50px; padding-top: 20px; border-top: 1px solid #ecf0f1; color: #7f8c8d; font-size: 12px; }
    </style>
</head>
<body>
    <h1>📊 Batch Q&A Analysis Summary</h1>

    <div class='meta'>
        <strong>Generated:</strong> " . date('Y-m-d H:i:s') . "<br>
        <strong>Total Q&A Pairs:</strong> " . count($all_qa) . "<br>
        <strong>Companies:</strong> " . count(array_unique(array_column($all_qa, 0))) . "
    </div>

    <h2>Executive Summary</h2>
    <div class='summary'>" . nl2br(htmlspecialchars($summary)) . "</div>

    <h2>Detailed Results</h2>
    <table>
        <thead>
            <tr>
                <th>Company</th>
                <th>Filing Date</th>
                <th>Form</th>
                <th>Question</th>
                <th>Answer</th>
            </tr>
        </thead>
        <tbody>";

    foreach ($all_qa as $qa) {
        $html .= "
            <tr>
                <td>" . htmlspecialchars($qa[0]) . "</td>
                <td>" . htmlspecialchars($qa[1]) . "</td>
                <td>" . htmlspecialchars($qa[2]) . "</td>
                <td>" . htmlspecialchars($qa[3]) . "</td>
                <td>" . htmlspecialchars(mb_substr($qa[4], 0, 500)) . (strlen($qa[4]) > 500 ? '...' : '') . "</td>
            </tr>";
    }

    $html .= "
        </tbody>
    </table>

    <div class='footer'>
        Generated by SEC Filing Analyzer | " . date('Y-m-d H:i:s') . "
    </div>
</body>
</html>";

    file_put_contents($pdf_file, $html);
    return $pdf_file;
}

function batch_qa_analysis_ajax($tickers_input, $form_types, $start_date, $end_date, $questions_input) {
    $tickers = array_map('trim', explode(',', strtoupper($tickers_input)));
    $questions = array_filter(array_map('trim', explode("\n", $questions_input)));

    list($llm, $embeddings) = setup_ai_clients();

    $log = [];
    $all_qa = [];
    $total_filings_count = 0;

    // First pass: count total filings across all companies
    $company_filings = [];
    foreach ($tickers as $ticker) {
        $company_info = get_company_cik($ticker);
        if (!$company_info) continue;

        $cik = $company_info['cik'];
        $filings_list = [];

        foreach ($form_types as $form_type) {
            $url = "https://www.sec.gov/cgi-bin/browse-edgar?action=getcompany&CIK={$cik}&type={$form_type}&dateb=&owner=exclude&output=xml&count=100";
            $response = make_request($url);
            if ($response['code'] !== 200) continue;

            $xml = @simplexml_load_string($response['body']);
            if ($xml === false) continue;

            foreach ($xml->results->filing as $filing) {
                $filing_date = (string)$filing->dateFiled;
                if ($filing_date >= $start_date && $filing_date <= $end_date) {
                    $filings_list[] = [
                        'date' => $filing_date,
                        'type' => (string)$filing->type,
                        'url' => (string)$filing->filingHREF,
                        'company' => $company_info['name']
                    ];
                }
            }
            usleep(100000);
        }

        $company_filings[$ticker] = $filings_list;
        $total_filings_count += count($filings_list);
    }

    $total_items = $total_filings_count * count($questions);
    $completed_items = 0;

    update_progress(5, 'Starting batch analysis...', "$total_filings_count filings × " . count($questions) . " questions = $total_items total");

    $log[] = "Processing " . count($tickers) . " companies with $total_filings_count filings and " . count($questions) . " questions...";
    $log[] = str_repeat("=", 80);

    // Process each company's filings
    foreach ($tickers as $company_idx => $ticker) {
        $company_num = $company_idx + 1;

        if (!isset($company_filings[$ticker]) || empty($company_filings[$ticker])) {
            $log[] = "\n✗ $ticker: No filings found in date range";
            continue;
        }

        $filings = $company_filings[$ticker];
        $log[] = "\nProcessing $ticker (" . count($filings) . " filings)...";

        try {
            // Process each filing individually
            foreach ($filings as $filing_idx => $filing) {
                $filing_num = $filing_idx + 1;
                $filing_id = $ticker . "_" . $filing['date'] . "_" . $filing['type'];

                update_progress(
                    5 + (($completed_items / (count($questions) * count($filings))) * 90),
                    "$ticker - Filing $filing_num/" . count($filings),
                    "{$filing['type']} filed {$filing['date']}"
                );

                $log[] = "  Filing $filing_num/" . count($filings) . ": {$filing['type']} ({$filing['date']})";

                // Extract text from this filing
                $use_enhanced = FEATURES['enable_enhanced_extraction'];
                $filing_text = extract_filing_text($filing['url'], $filing['type'], $filing['date'], $use_enhanced);

                if (!$filing_text) {
                    $log[] = "    ✗ Failed to extract text";
                    $completed_items += count($questions);
                    continue;
                }

                // Chunk and create embeddings for this specific filing
                $chunks = chunk_text($filing_text, 2000, 300);

                // Generate embeddings
                $batch_size = 50;
                $filing_embeddings = [];
                for ($i = 0; $i < count($chunks); $i += $batch_size) {
                    $batch = array_slice($chunks, $i, $batch_size);
                    $batch_embeddings = $embeddings->embed_batch($batch);
                    $filing_embeddings = array_merge($filing_embeddings, $batch_embeddings);
                }

                // Create vector store for this filing
                $filing_vector_store = new SimpleVectorStore();
                $filing_vector_store->add_documents($chunks, $filing_embeddings);

                // Answer questions for this filing
                foreach ($questions as $q_idx => $question) {
                    $question_num = $q_idx + 1;
                    $completed_items++;

                    update_progress(
                        5 + (($completed_items / $total_items) * 90),
                        "$ticker - Filing $filing_num/" . count($filings),
                        "Question $question_num/" . count($questions) . ": " . mb_substr($question, 0, 40) . "..."
                    );

                    // Embed and search
                    $query_embedding = $embeddings->embed_text($question);
                    $results = $filing_vector_store->similarity_search($query_embedding, 15);

                    // Build context
                    $context_parts = [];
                    foreach ($results as $i => $result) {
                        $context_parts[] = "[" . ($i + 1) . "] " . mb_substr($result['text'], 0, 1000);
                    }
                    $context = implode("\n\n", $context_parts);

                    // Get answer
                    $messages = [
                        ['role' => 'system', 'content' => 'You are a financial analyst expert at analyzing SEC filings. Provide detailed, accurate answers based on the provided context.'],
                        ['role' => 'user', 'content' => "Context from {$filing['type']} filed {$filing['date']}:\n\n{$context}\n\nQuestion: {$question}\n\nProvide a comprehensive answer."]
                    ];

                    $answer = $llm->chat($messages);

                    // Add to results: Company, Filing Date, Form Type, Question, Answer
                    $all_qa[] = [$filing['company'], $filing['date'], $filing['type'], $question, $answer];

                    $log[] = "    ✓ Q" . $question_num . ": " . mb_substr($question, 0, 50) . "...";
                }

                usleep(100000); // Brief pause between filings
            }

            // Old cache-based code removed - batch mode now processes each filing separately
        } catch (Exception $e) {
            $log[] = "  ✗ Error: " . $e->getMessage();
            // Skip remaining items for this company
            $remaining_filings = count($filings) - ($filing_idx ?? 0);
            $completed_items += ($remaining_filings * count($questions));
        }
    }

    // Save CSV
    update_progress(92, 'Saving results...', 'Writing CSV file');

    if (!empty($all_qa)) {
        $timestamp = date('Y-m-d_H-i-s');
        $csv_file = DATA_DIR . "/batch_qa_{$timestamp}.csv";

        $fp = fopen($csv_file, 'w');
        fputcsv($fp, ['Company', 'Filing Date', 'Form Type', 'Question', 'Answer']);
        foreach ($all_qa as $row) {
            fputcsv($fp, array_map('csv_safe', $row));
        }
        fclose($fp);

        $log[] = "\n✓ Batch complete! Generated " . count($all_qa) . " Q&A pairs.";
        $log[] = "✓ Results saved to CSV";

        // Generate AI summary
        update_progress(95, 'Generating AI summary...', 'Analyzing results');
        $summary = generate_batch_summary($all_qa, $llm);

        // Create PDF summary
        update_progress(98, 'Creating PDF summary...', 'Formatting document');
        $pdf_file = create_summary_pdf($summary, $all_qa, $timestamp);

        if ($pdf_file) {
            $log[] = "✓ AI summary PDF generated";
        }

        update_progress(100, 'Complete!', count($all_qa) . ' Q&A pairs saved');

        return [
            'log' => implode("\n", $log),
            'csv_file' => '?action=download&name=' . rawurlencode(basename($csv_file)),
            'pdf_file' => $pdf_file ? '?action=download&name=' . rawurlencode(basename($pdf_file)) : null
        ];
    } else {
        $log[] = "\n✗ No results generated";
        update_progress(100, 'Complete', 'No results generated');
        return ['log' => implode("\n", $log)];
    }
}

function preprocess_filings_ajax($tickers_input, $form_types, $start_date, $end_date) {
    $tickers = array_map('trim', explode(',', strtoupper($tickers_input)));

    list($llm, $embeddings) = setup_ai_clients();

    $log = [];
    $successful = [];
    $failed = [];
    $skipped = [];

    $log[] = "Pre-processing " . count($tickers) . " companies...";
    $log[] = "Companies: " . implode(', ', $tickers);
    $log[] = "Forms: " . implode(', ', $form_types);
    $log[] = "Date Range: {$start_date} to {$end_date}";
    $log[] = str_repeat("=", 80);

    foreach ($tickers as $i => $ticker) {
        $log[] = "\n[" . ($i + 1) . "/" . count($tickers) . "] Processing {$ticker}...";

        $index_key = generate_index_key($ticker, $form_types, $start_date, $end_date);

        if (index_exists($index_key)) {
            $log[] = "  ✓ Already cached, skipping";
            $skipped[] = $ticker;
            continue;
        }

        try {
            $company_info = get_company_cik($ticker);
            if (!$company_info) {
                $log[] = "  ✗ Failed: Could not find company";
                $failed[] = $ticker;
                continue;
            }

            $cik = $company_info['cik'];
            $company_name = $company_info['name'];

            $log[] = "   Downloading filings...";

            $all_text = [];

            foreach ($form_types as $form_type) {
                $url = "https://www.sec.gov/cgi-bin/browse-edgar?action=getcompany&CIK={$cik}&type={$form_type}&dateb=&owner=exclude&output=xml&count=100";

                $response = make_request($url);
                if ($response['code'] !== 200) continue;

                $xml = @simplexml_load_string($response['body']);
                if ($xml === false) continue;

                foreach ($xml->results->filing as $filing) {
                    $filing_date = (string)$filing->dateFiled;

                    if ($filing_date >= $start_date && $filing_date <= $end_date) {
                        $use_enhanced = FEATURES['enable_enhanced_extraction'];
                        $text = extract_filing_text((string)$filing->filingHREF, (string)$filing->type, $filing_date, $use_enhanced);
                        if ($text) {
                            $all_text[] = $text;
                        }
                    }
                }

                usleep(200000);
            }

            if (empty($all_text)) {
                $log[] = "  ✗ Failed: No filings found";
                $failed[] = $ticker;
                continue;
            }

            $log[] = "   Generating embeddings...";

            $combined_text = implode("\n\n", $all_text);
            $chunks = chunk_text($combined_text, 1000, 200);

            $batch_size = 20;
            $all_embeddings = [];

            for ($j = 0; $j < count($chunks); $j += $batch_size) {
                $batch = array_slice($chunks, $j, $batch_size);
                $batch_embeddings = $embeddings->embed_batch($batch);
                $all_embeddings = array_merge($all_embeddings, $batch_embeddings);
            }

            $vector_store = new SimpleVectorStore();
            $vector_store->add_documents($chunks, $all_embeddings);
            $vector_store->save(INDEX_DIR . "/{$index_key}.json");

            $meta = [
                'company_name' => $company_name,
                'filing_info' => implode(', ', $form_types) . " ({$start_date} to {$end_date})",
                'ticker' => $ticker,
                'forms' => $form_types,
                'date_range' => "{$start_date} to {$end_date}",
                'num_docs' => count($chunks),
                'created' => date('Y-m-d H:i:s')
            ];
            file_put_contents(INDEX_DIR . "/{$index_key}_meta.json", json_encode($meta));

            $log[] = "  ✓ Successfully pre-processed and cached!";
            $successful[] = $ticker;

        } catch (Exception $e) {
            $log[] = "  ✗ Error: " . $e->getMessage();
            $failed[] = $ticker;
        }
    }

    $log[] = "\n" . str_repeat("=", 80);
    $log[] = "PRE-PROCESSING SUMMARY";
    $log[] = str_repeat("=", 80);
    $log[] = "✓ Successful: " . count($successful) . " - " . implode(', ', $successful ?: ['None']);
    $log[] = "⏭  Skipped (already cached): " . count($skipped) . " - " . implode(', ', $skipped ?: ['None']);
    $log[] = "✗ Failed: " . count($failed) . " - " . implode(', ', $failed ?: ['None']);
    $log[] = str_repeat("=", 80);

    return ['log' => implode("\n", $log)];
}
