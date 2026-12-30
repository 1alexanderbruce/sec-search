<?php
/**
 * SEC Search - question answering over SEC filings (PHP 7.4+)
 */

session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax']);
session_start();
error_reporting(E_ALL);
ini_set('display_errors', 0); // Don't display errors directly (we'll handle them)
ini_set('log_errors', 1);
set_time_limit(3600);
ini_set('memory_limit', '2G');

function env_value_early($name, $default) {
    $v = getenv($name);
    return ($v === false || $v === '') ? $default : $v;
}

// Custom error handler for AJAX requests
function ajax_error_handler($errno, $errstr, $errfile, $errline) {
    if (isset($_GET['action'])) {
        $error_msg = "PHP Error [$errno]: $errstr in $errfile on line $errline"; // logged only, never sent to the browser
        error_log($error_msg);
        file_put_contents(DATA_DIR . '/debug.log', "[" . date('Y-m-d H:i:s') . "] $error_msg\n", FILE_APPEND);
    }
    return false; // Let PHP handle it normally
}

// Register shutdown function to catch fatal errors
function ajax_shutdown_handler() {
    if (isset($_GET['action'])) {
        $error = error_get_last();
        if ($error !== NULL && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR])) {
            header('Content-Type: application/json');
            $error_msg = "Fatal error: {$error['message']} in {$error['file']} on line {$error['line']}";
            error_log($error_msg);
            file_put_contents(DATA_DIR . '/debug.log', "[" . date('Y-m-d H:i:s') . "] FATAL: $error_msg\n", FILE_APPEND);
            echo json_encode(['error' => 'Server error. See the server log for details.']);
            exit;
        }
    }
}

set_error_handler('ajax_error_handler');
register_shutdown_function('ajax_shutdown_handler');

// Constants
define('DATA_DIR', env_value_early('SECRAG_DATA_DIR', __DIR__ . '/data'));
define('INDEX_DIR', env_value_early('SECRAG_INDEX_DIR', __DIR__ . '/index'));

// Create directories (private: owner only)
if (!is_dir(DATA_DIR)) mkdir(DATA_DIR, 0700, true);
if (!is_dir(INDEX_DIR)) mkdir(INDEX_DIR, 0700, true);

// Include configuration and limits
require_once __DIR__ . '/config.php';

// Include utility functions
require_once __DIR__ . '/functions.php';

// Load settings from the environment / .env
load_env();

// The SEC requires every automated client to identify itself, e.g. "Your Name your.email@example.com"
define('USER_AGENT', trim((string)env_value('SEC_USER_AGENT', '')));
define('COST_PER_INPUT_TOKEN', (float)env_value('COST_PER_INPUT_TOKEN', 0.000003));
define('COST_PER_OUTPUT_TOKEN', (float)env_value('COST_PER_OUTPUT_TOKEN', 0.000015));

// Apply limits
set_time_limit(LIMITS['max_execution_time']);
ini_set('memory_limit', LIMITS['max_memory_mb'] . 'M');

// Initialize session variables
if (!isset($_SESSION['qa_history'])) {
    $_SESSION['qa_history'] = [];
}
if (!isset($_SESSION['total_cost'])) {
    $_SESSION['total_cost'] = 0;
}
if (!isset($_SESSION['vector_store_key'])) {
    $_SESSION['vector_store_key'] = null;
}
if (!isset($_SESSION['company_name'])) {
    $_SESSION['company_name'] = null;
}
if (!isset($_SESSION['filing_info'])) {
    $_SESSION['filing_info'] = null;
}

// Handle AJAX requests
if (isset($_GET['action']) && $_GET['action'] === 'download') {
    session_write_close();
    download_batch_file((string)($_GET['name'] ?? ''));
    exit;
}

if (isset($_GET['action'])) {
    header('Content-Type: application/json');

    // Log the request
    file_put_contents(DATA_DIR . '/debug.log', "[" . date('Y-m-d H:i:s') . "] AJAX Request: {$_GET['action']}\n", FILE_APPEND);

    try {
        // Apply rate limiting (except for simple queries and progress polling)
        if (!in_array($_GET['action'], ['get_form_types', 'get_form_types_multi', 'get_cache_info', 'get_progress', 'get_usage_stats'])) {
            check_rate_limit();
        }

        switch ($_GET['action']) {
            case 'get_form_types':
                echo json_encode(get_available_form_types($_POST['ticker'] ?? ''));
                break;
            case 'get_form_types_multi':
                echo json_encode(get_available_form_types_multi($_POST['tickers'] ?? ''));
                break;
            case 'get_available_filings':
                $form_types = json_decode($_POST['form_types'], true);
                validate_form_types($form_types);
                validate_date_range($_POST['start_date'], $_POST['end_date']);

                echo json_encode(get_available_filings_list(
                    $_POST['ticker'],
                    $form_types,
                    $_POST['start_date'],
                    $_POST['end_date']
                ));
                break;
            case 'load_filings':
                session_write_close(); // release the session lock so progress polling is not blocked behind this long request
                update_progress(1, 'Starting...', 'Waiting for the server'); // overwrite the previous run's 100% so the bar starts from zero
                $form_types = json_decode($_POST['form_types'], true);
                validate_form_types($form_types);
                validate_date_range($_POST['start_date'], $_POST['end_date']);
                check_cache_size();

                echo json_encode(load_filings_ajax(
                    $_POST['ticker'],
                    $form_types,
                    $_POST['start_date'],
                    $_POST['end_date'],
                    json_decode($_POST['selected_filings'] ?? '[]', true)
                ));
                break;
            case 'ask_question':
                check_session_limits();
                session_write_close(); // release the session lock so progress polling is not blocked behind this long request
                update_progress(1, 'Starting...', 'Waiting for the server'); // overwrite the previous run's 100% so the bar starts from zero

                $num_chunks = (int)($_POST['num_chunks'] ?? LIMITS['default_chunks']);
                if ($num_chunks > LIMITS['max_chunks_per_query']) {
                    $num_chunks = LIMITS['max_chunks_per_query'];
                }

                echo json_encode(ask_question_ajax(
                    $_POST['question'],
                    $num_chunks,
                    $_POST['keywords'] ?? '',
                    !empty($_POST['show_chunks']) && $_POST['show_chunks'] !== '0',
                    !isset($_POST['multi']) || $_POST['multi'] !== '0'
                ));
                break;
            case 'clear_history':
                $_SESSION['qa_history'] = [];
                $_SESSION['total_cost'] = 0;
                echo json_encode(['success' => true]);
                break;
            case 'export_csv':
                export_qa_csv();
                exit;
            case 'get_cache_info':
                echo json_encode(get_cached_indexes_info());
                break;
            case 'batch_qa':
                session_write_close(); // release the session lock so progress polling is not blocked behind this long request
                update_progress(1, 'Starting...', 'Waiting for the server'); // overwrite the previous run's 100% so the bar starts from zero
                if (!FEATURES['enable_batch_mode']) {
                    throw new Exception("Batch mode is disabled");
                }

                $tickers = validate_ticker_list($_POST['tickers']);
                $form_types = json_decode($_POST['form_types'], true);
                validate_form_types($form_types);
                validate_date_range($_POST['start_date'], $_POST['end_date']);

                // Validate questions
                $questions = array_filter(array_map('trim', explode("\n", $_POST['questions'])));
                if (count($questions) > LIMITS['max_batch_questions']) {
                    throw new Exception("Too many questions. Maximum: " . LIMITS['max_batch_questions']);
                }

                echo json_encode(batch_qa_analysis_ajax(
                    $_POST['tickers'],
                    $form_types,
                    $_POST['start_date'],
                    $_POST['end_date'],
                    $_POST['questions']
                ));
                break;
            case 'preprocess':
                session_write_close(); // release the session lock so progress polling is not blocked behind this long request
                update_progress(1, 'Starting...', 'Waiting for the server'); // overwrite the previous run's 100% so the bar starts from zero
                if (!FEATURES['enable_preprocessing']) {
                    throw new Exception("Pre-processing is disabled");
                }

                $tickers = validate_ticker_list($_POST['tickers']);
                $form_types = json_decode($_POST['form_types'], true);
                validate_form_types($form_types);
                validate_date_range($_POST['start_date'], $_POST['end_date']);
                check_cache_size();

                echo json_encode(preprocess_filings_ajax(
                    $_POST['tickers'],
                    $form_types,
                    $_POST['start_date'],
                    $_POST['end_date']
                ));
                break;
            case 'get_usage_stats':
                echo json_encode(get_usage_stats());
                break;
            case 'get_progress':
                echo json_encode(get_current_progress());
                break;
            default:
                echo json_encode(['error' => 'Unknown action']);
        }
    } catch (Exception $e) {
        $error_msg = "Exception in {$_GET['action']}: " . $e->getMessage() . "\n" . $e->getTraceAsString();
        error_log($error_msg);
        file_put_contents(DATA_DIR . '/debug.log', "[" . date('Y-m-d H:i:s') . "] $error_msg\n", FILE_APPEND);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit;
}

// If we get here, show the HTML interface
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SEC Search</title>
    <style>
        :root {
            --navy: #0b2545; --blue: #1d4e89; --ink: #1b2733; --muted: #5b6b7b; --line: #d8dee6; --line-soft: #e8ecf1;
            --bg: #f3f5f8; --surface: #ffffff; --tint: #f7f9fb;
            --ok-bg: #edf5ee; --ok-fg: #1f5130; --warn-bg: #fdf3e2; --warn-fg: #7a4a00; --err-bg: #fbeceb; --err-fg: #7a1c14;
            --gutter: max(24px, calc((100% - 1240px) / 2));
        }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: "Segoe UI", "Helvetica Neue", Helvetica, Arial, sans-serif; font-size: 14px; line-height: 1.5; background: var(--bg); color: var(--ink); min-height: 100vh; }
        code, pre { font-family: Consolas, "SFMono-Regular", Menlo, "Courier New", monospace; }
        .container { max-width: none; margin: 0; background: transparent; }

        .header { background: var(--navy); color: #fff; border-bottom: 3px solid var(--blue); padding: 26px var(--gutter) 20px; text-align: left; }
        .header h1 { font-size: 24px; font-weight: 600; letter-spacing: 0.2px; margin: 0; }
        .header p { color: #b9c7d9; font-size: 13px; margin-top: 4px; opacity: 1; }

        .tabs { display: flex; background: var(--surface); border-bottom: 1px solid var(--line); overflow-x: auto; overflow-y: hidden; padding: 0 var(--gutter); gap: 4px; }
        .tab { padding: 12px 16px; cursor: pointer; border: none; background: transparent; font-size: 13px; font-weight: 400; color: var(--muted); white-space: nowrap;
               border-bottom: 3px solid transparent; margin-bottom: -1px; border-radius: 0; }
        .tab:hover { background: var(--tint); color: var(--blue); }
        .tab.active { color: var(--navy); font-weight: 600; border-bottom-color: var(--blue); background: transparent; }

        .tab-content { display: none; max-width: 1240px; margin: 18px auto 36px; padding: 22px 24px; background: var(--surface); border: 1px solid var(--line); border-radius: 4px; }
        .tab-content.active { display: block; }
        @media (max-width: 1290px) { .tab-content { margin-left: 24px; margin-right: 24px; } }

        .form-group { margin-bottom: 18px; }
        label { display: block; font-weight: 600; margin-bottom: 6px; color: var(--ink); font-size: 13px; }
        input[type="text"], input[type="date"], textarea, select { width: 100%; padding: 9px 12px; border: 1px solid var(--line); border-radius: 4px; font-size: 14px; font-family: inherit; background: var(--surface); color: var(--ink); }
        input:focus, textarea:focus, select:focus { outline: none; border-color: var(--blue); box-shadow: 0 0 0 3px rgba(29, 78, 137, 0.15); }

        .checkbox-group { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 10px; margin-top: 8px; }
        .checkbox-item { display: flex; align-items: center; padding: 8px 10px; background: var(--tint); border: 1px solid var(--line); border-radius: 4px; cursor: pointer; }
        .checkbox-item:hover { border-color: var(--blue); background: #eef3f9; }
        .checkbox-item input[type="checkbox"] { width: auto; margin-right: 8px; cursor: pointer; }

        button { padding: 9px 18px; border: 1px solid transparent; border-radius: 4px; font-size: 13px; font-weight: 600; cursor: pointer; font-family: inherit; }
        .btn-primary { background: var(--blue); color: #fff; }
        .btn-primary:hover { background: var(--navy); }
        .btn-primary:disabled { opacity: 0.55; cursor: not-allowed; }
        .btn-secondary { background: var(--surface); color: var(--blue); border-color: var(--line); }
        .btn-secondary:hover { background: var(--tint); border-color: var(--blue); }

        .row { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
        @media (max-width: 768px) { .row { grid-template-columns: 1fr; } }

        .output-box { background: var(--tint); border: 1px solid var(--line); border-radius: 4px; padding: 16px; margin-top: 16px; min-height: 100px; max-height: 500px; overflow-y: auto; }
        .loading { text-align: center; padding: 40px; color: var(--muted); }
        .spinner { border: 3px solid var(--line-soft); border-top: 3px solid var(--blue); border-radius: 50%; width: 36px; height: 36px; animation: spin 1s linear infinite; margin: 0 auto 15px; }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }

        .success { color: var(--ok-fg); font-weight: 600; }
        .error { color: var(--err-fg); font-weight: 600; }
        .info { background: var(--tint); border: 1px solid var(--line); border-left: 4px solid var(--blue); padding: 12px 14px; margin: 14px 0; border-radius: 4px; }

        .accordion { margin-top: 18px; }
        .accordion-header { background: var(--tint); border: 1px solid var(--line); padding: 12px 14px; cursor: pointer; border-radius: 4px; font-weight: 600; display: flex; justify-content: space-between; align-items: center; }
        .accordion-header:hover { background: var(--line-soft); }
        .accordion-content { display: none; padding: 18px; border: 1px solid var(--line); border-top: none; border-radius: 0 0 4px 4px; }
        .accordion-content.active { display: block; }

        .cost-display { background: var(--warn-bg); border: 1px solid #f0dcb4; padding: 12px 14px; border-radius: 4px; margin: 14px 0; font-weight: 600; color: var(--warn-fg); }

        .qa-history { max-height: 400px; overflow-y: auto; }
        .qa-item { background: var(--surface); border: 1px solid var(--line); padding: 14px; margin-bottom: 10px; border-radius: 4px; border-left: 4px solid var(--blue); }
        .qa-question { font-weight: 600; color: var(--ink); margin-bottom: 8px; }
        .qa-answer { color: #33414f; line-height: 1.6; }

        .section-title { font-size: 17px; font-weight: 600; margin: 24px 0 12px; color: var(--navy); padding-bottom: 6px; border-bottom: 1px solid var(--line-soft); }
        .help-text { font-size: 12px; color: var(--muted); margin-top: 5px; }
        .slider-container { margin: 20px 0; }
        .slider-value { display: inline-block; background: var(--blue); color: #fff; padding: 2px 10px; border-radius: 10px; font-size: 12px; font-weight: 600; margin-left: 10px; }
        input[type="range"] { width: 100%; margin-top: 10px; }

        .three-col { display: grid; grid-template-columns: 2fr 1fr; gap: 30px; }
        @media (max-width: 968px) { .three-col { grid-template-columns: 1fr; } }

        pre { background: var(--ink); color: #e2e8f0; padding: 14px; border-radius: 4px; overflow-x: auto; font-size: 13px; }

        .status-badge { display: inline-block; padding: 3px 10px; border-radius: 10px; font-size: 12px; font-weight: 600; }
        .status-success { background: var(--ok-bg); color: var(--ok-fg); }
        .status-error { background: var(--err-bg); color: var(--err-fg); }
        .status-processing { background: #e4edf7; color: var(--blue); }

        .usage-stats { max-width: 1240px; margin: 18px auto 0; background: var(--surface); border: 1px solid var(--line); border-radius: 4px; padding: 12px 24px; display: flex; justify-content: space-between; align-items: center; font-size: 13px; }
        @media (max-width: 1290px) { .usage-stats { margin-left: 24px; margin-right: 24px; } }
        .usage-stats-item { display: flex; flex-direction: column; align-items: center; gap: 4px; }
        .usage-stats-label { color: var(--muted); font-size: 11px; text-transform: uppercase; letter-spacing: 0.5px; }
        .usage-stats-value { color: var(--ink); font-weight: 600; font-size: 16px; }
        .usage-stats-value.warning { color: var(--warn-fg); }
        .usage-stats-value.danger { color: var(--err-fg); }

        .limits-info { background: var(--warn-bg); border: 1px solid #f0dcb4; border-left: 4px solid #d99a2b; padding: 12px; margin: 16px 0; border-radius: 4px; font-size: 13px; }
        .limits-info strong { display: block; margin-bottom: 8px; color: var(--warn-fg); }
        .limits-info ul { margin: 0; padding-left: 20px; color: var(--warn-fg); }
    </style>
</head>
<body>
<?php if (USER_AGENT === ''): ?>
<div style="background:#fff4e5;border-bottom:1px solid #e0b872;padding:10px 24px;color:#7a4b00;">
    Setup needed: set SEC_USER_AGENT in .env (for example "Your Name your.email@example.com"). The SEC requires it on every request.
</div>
<?php endif; ?>
    <div class="container">
        <div class="header">
            <h1>SEC Search</h1>
            <p>Ask questions about public SEC filings</p>
        </div>

        <!-- Usage Stats -->
        <div class="usage-stats" id="usage-stats">
            <div class="usage-stats-item">
                <div class="usage-stats-label">Questions Asked</div>
                <div class="usage-stats-value" id="stat-questions">0 / <?php echo LIMITS['max_questions_per_session']; ?></div>
            </div>
            <div class="usage-stats-item">
                <div class="usage-stats-label">Estimated Cost</div>
                <div class="usage-stats-value" id="stat-cost">$0.00 / $<?php echo number_format(LIMITS['max_cost_per_session'], 2); ?></div>
            </div>
            <div class="usage-stats-item">
                <div class="usage-stats-label">Cache Indexes</div>
                <div class="usage-stats-value" id="stat-cache"><?php echo count(glob(INDEX_DIR . '/*.json')); ?></div>
            </div>
            <div class="usage-stats-item">
                <div class="usage-stats-label">Session Time</div>
                <div class="usage-stats-value" id="stat-time">0m</div>
            </div>
        </div>

        <div class="tabs">
            <button class="tab active" onclick="switchTab(0)">Interactive Q&A</button>
            <button class="tab" onclick="switchTab(1)">View Cache</button>
            <button class="tab" onclick="switchTab(2)">Batch Q&A</button>
            <button class="tab" onclick="switchTab(3)">Pre-process</button>
        </div>

        <!-- Tab 1: Load Filings -->
        <div class="tab-content active">
            <div class="section-title">Step 1: Enter Ticker and Date Range</div>

            <div class="limits-info">
                <strong>Usage Limits</strong>
                <ul>
                    <li>Max <?php echo LIMITS['max_filings_per_company']; ?> filings per company</li>
                    <li>Max <?php echo LIMITS['max_forms_per_query']; ?> form types at once</li>
                    <li>Max <?php echo number_format(LIMITS['max_date_range_days']/365, 1); ?> years of data</li>
                    <li>Max <?php echo LIMITS['max_questions_per_session']; ?> questions per session</li>
                    <li>Individual filing limit: <?php echo LIMITS['max_filing_size_mb']; ?>MB</li>
                </ul>
            </div>

            <div class="row">
                <div class="form-group">
                    <label for="ticker">Ticker Symbol</label>
                    <input type="text" id="ticker" placeholder="e.g., AAPL" value="AAPL">
                </div>

                <div class="form-group">
                    <label>Start Date</label>
                    <input type="text" id="start_date" placeholder="YYYY-MM-DD" value="2023-01-01">
                </div>
            </div>

            <div class="row">
                <div class="form-group">
                    <label>Form Types</label>
                    <div class="checkbox-group" id="form_types">
                        <label class="checkbox-item">
                            <input type="checkbox" name="form_types" value="10-K" checked> 10-K
                        </label>
                        <label class="checkbox-item">
                            <input type="checkbox" name="form_types" value="10-Q"> 10-Q
                        </label>
                        <label class="checkbox-item">
                            <input type="checkbox" name="form_types" value="8-K"> 8-K
                        </label>
                        <label class="checkbox-item">
                            <input type="checkbox" name="form_types" value="DEF 14A"> DEF 14A
                        </label>
                        <label class="checkbox-item">
                            <input type="checkbox" name="form_types" value="S-1"> S-1
                        </label>
                    </div>
                </div>

                <div class="form-group">
                    <label>End Date</label>
                    <input type="text" id="end_date" placeholder="YYYY-MM-DD" value="<?php echo date('Y-m-d'); ?>">
                </div>
            </div>

            <div class="section-title">Step 2: Select Specific Filings (Optional)</div>
            <p class="help-text">Click below to see available filings and select which ones to include</p>

            <button class="btn-secondary" onclick="findAvailableFilings()" style="margin-top: 10px;">
                Find Available Filings
            </button>

            <div id="available_filings_container" style="display: none; margin-top: 20px;">
                <div class="form-group">
                    <label>Select Filings to Load</label>
                    <div class="checkbox-group" id="available_filings"></div>
                </div>
            </div>

            <div class="section-title" style="margin-top: 30px;">Step 3: Load Filings</div>
            <button class="btn-primary" onclick="loadFilings()" style="width: 100%; padding: 16px; font-size: 16px;">
                Load Selected Filings
            </button>

            <div id="load_output" class="output-box" style="display: none;"></div>

            <!-- Progress Bar -->
            <div id="progress_container" style="display: none; margin-top: 20px;">
                <div style="margin-bottom: 10px;">
                    <strong id="progress_message">Loading...</strong>
                    <span id="progress_time" style="float: right; color: #1d4e89;"></span>
                </div>
                <div style="background: #e2e8f0; border-radius: 8px; height: 24px; overflow: hidden;">
                    <div id="progress_bar" style="background: #1d4e89; height: 100%; width: 0%; transition: width 0.3s; display: flex; align-items: center; justify-content: center; color: white; font-size: 12px; font-weight: 600;"></div>
                </div>
                <div id="progress_details" style="margin-top: 8px; font-size: 12px; color: #718096;"></div>
            </div>

            <!-- Combined Q&A Section -->
            <hr style="margin: 40px 0; border: none; border-top: 2px solid #e2e8f0;">

            <div class="three-col" style="margin-top: 30px;">
                <div>
                    <div class="section-title">Step 4: Ask Questions</div>

                    <div class="form-group">
                        <label for="question">Your Question</label>
                        <textarea id="question" rows="4" placeholder="e.g., What are the major risk factors mentioned in the filings?"></textarea>
                    </div>

                    <div class="accordion">
                        <div class="accordion-header" onclick="toggleAccordion(this)">
                            <span>Advanced Settings</span>
                            <span>▼</span>
                        </div>
                        <div class="accordion-content">
                            <div class="slider-container">
                                <label>Number of chunks to retrieve
                                    <span class="slider-value" id="num_chunks_value">40</span>
                                </label>
                                <input type="range" id="num_chunks" min="5" max="60" step="5" value="40"
                                       oninput="document.getElementById('num_chunks_value').textContent = this.value">
                                <p class="help-text">Increase if answer seems incomplete or missing information</p>
                            </div>

                            <div class="form-group">
                                <label>Force include keywords (optional)</label>
                                <input type="text" id="keywords" placeholder="e.g., tariff, tax, revenue (comma-separated)">
                                <p class="help-text">Hybrid search: retrieves chunks containing these keywords in addition to semantic matches</p>
                            </div>

                            <label class="checkbox-item">
                                <input type="checkbox" id="multi_search" checked> Multi-search (recommended)
                            </label>
                            <p class="help-text" style="margin: 8px 0 14px;">The model first splits the question into 2-4 focused searches (for example one per year or line item), so questions that need several figures find all of them. Adds a few seconds.</p>

                            <label class="checkbox-item">
                                <input type="checkbox" id="show_chunks"> Show retrieved chunks (for debugging)
                            </label>
                        </div>
                    </div>

                    <button class="btn-primary" onclick="askQuestion()" style="margin-top: 20px; width: 100%;">
                        Ask Question
                    </button>

                    <!-- Progress Bar for Q&A -->
                    <div id="qa_progress_container" style="display: none; margin-top: 20px;">
                        <div style="margin-bottom: 10px;">
                            <strong id="qa_progress_message">Analyzing...</strong>
                            <span id="qa_progress_time" style="float: right; color: #1d4e89;"></span>
                        </div>
                        <div style="background: #e2e8f0; border-radius: 8px; height: 24px; overflow: hidden;">
                            <div id="qa_progress_bar" style="background: #1d4e89; height: 100%; width: 0%; transition: width 0.3s; display: flex; align-items: center; justify-content: center; color: white; font-size: 12px; font-weight: 600;"></div>
                        </div>
                        <div id="qa_progress_details" style="margin-top: 8px; font-size: 12px; color: #718096;"></div>
                    </div>

                    <div id="answer_output" class="output-box" style="display: none; margin-top: 20px;"></div>
                </div>

                <div>
                    <div class="section-title">Token Cost Estimator</div>
                    <div class="cost-display" id="cost_display">
                        Session Total: $0.000000
                    </div>

                    <div class="section-title">Q&A History</div>
                    <div class="output-box qa-history" id="qa_history">
                        <p style="text-align: center; color: #718096;">No questions asked yet</p>
                    </div>

                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-top: 15px;">
                        <button class="btn-secondary" onclick="clearHistory()">Clear History</button>
                        <button class="btn-secondary" onclick="exportCSV()">Export CSV</button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Tab 1: View Cache -->
        <div class="tab-content">
            <div class="section-title">Cached Indexes</div>
            <button class="btn-secondary" onclick="refreshCache()">Refresh Cache List</button>
            <div id="cache_output" class="output-box" style="margin-top: 20px;">
                <div class="loading">
                    <div class="spinner"></div>
                    Loading cache information...
                </div>
            </div>
        </div>

        <!-- Tab 3: Batch Q&A -->
        <div class="tab-content">
            <div class="info">
                <strong>Batch Q&A Analysis</strong><br>
                Analyze multiple companies with multiple questions at once. All results will be exported to a single CSV file.
            </div>

            <div class="row">
                <div class="form-group">
                    <label>Ticker Symbols (comma-separated)</label>
                    <input type="text" id="batch_tickers" placeholder="e.g., AAPL,MSFT,GOOG" value="AAPL">
                </div>

                <div class="form-group">
                    <label>Start Date</label>
                    <input type="text" id="batch_start" placeholder="YYYY-MM-DD" value="2023-01-01">
                </div>
            </div>

            <div class="row">
                <div class="form-group">
                    <label>Form Types</label>
                    <div class="checkbox-group" id="batch_form_types">
                        <label class="checkbox-item">
                            <input type="checkbox" name="batch_form_types" value="10-K" checked> 10-K
                        </label>
                        <label class="checkbox-item">
                            <input type="checkbox" name="batch_form_types" value="10-Q"> 10-Q
                        </label>
                        <label class="checkbox-item">
                            <input type="checkbox" name="batch_form_types" value="8-K"> 8-K
                        </label>
                    </div>
                </div>

                <div class="form-group">
                    <label>End Date</label>
                    <input type="text" id="batch_end" placeholder="YYYY-MM-DD" value="<?php echo date('Y-m-d'); ?>">
                </div>
            </div>

            <div class="form-group">
                <label>Questions (one per line)</label>
                <textarea id="batch_questions" rows="6" placeholder="What are the major risk factors?&#10;Summarize the financial performance.&#10;What are the revenue trends?"></textarea>
                <p class="help-text">Example: Enter 2 companies and 3 questions = 6 Q&A pairs generated</p>
            </div>

            <button class="btn-primary" onclick="runBatchQA()" style="width: 100%; padding: 16px; font-size: 16px;">
                Run Batch Analysis
            </button>

            <!-- Progress Bar for Batch Analysis -->
            <div id="batch_progress_container" style="display: none; margin-top: 20px;">
                <div style="margin-bottom: 10px;">
                    <strong id="batch_progress_message">Processing...</strong>
                    <span id="batch_progress_time" style="float: right; color: #1d4e89;"></span>
                </div>
                <div style="background: #e2e8f0; border-radius: 8px; height: 24px; overflow: hidden;">
                    <div id="batch_progress_bar" style="background: #1d4e89; height: 100%; width: 0%; transition: width 0.3s; display: flex; align-items: center; justify-content: center; color: white; font-size: 12px; font-weight: 600;"></div>
                </div>
                <div id="batch_progress_details" style="margin-top: 8px; font-size: 12px; color: #718096;"></div>
            </div>

            <div id="batch_output" class="output-box" style="display: none; margin-top: 20px;"></div>
        </div>

        <!-- Tab 4: Pre-process -->
        <div class="tab-content">
            <div class="info">
                <strong>Pre-process Filings</strong><br>
                Pre-compute embeddings for multiple companies to speed up future queries.
            </div>

            <div class="row">
                <div class="form-group">
                    <label>Ticker Symbols (comma-separated)</label>
                    <input type="text" id="pp_tickers" placeholder="e.g., AAPL,MSFT,GOOG" value="AAPL,MSFT">
                </div>

                <div class="form-group">
                    <label>Start Date</label>
                    <input type="text" id="pp_start" placeholder="YYYY-MM-DD" value="2023-01-01">
                </div>
            </div>

            <div class="row">
                <div class="form-group">
                    <label>Form Types</label>
                    <div class="checkbox-group" id="pp_form_types_container">
                        <label class="checkbox-item">
                            <input type="checkbox" name="pp_form_types" value="10-K" checked> 10-K
                        </label>
                        <label class="checkbox-item">
                            <input type="checkbox" name="pp_form_types" value="10-Q"> 10-Q
                        </label>
                        <label class="checkbox-item">
                            <input type="checkbox" name="pp_form_types" value="8-K"> 8-K
                        </label>
                    </div>
                </div>

                <div class="form-group">
                    <label>End Date</label>
                    <input type="text" id="pp_end" placeholder="YYYY-MM-DD" value="<?php echo date('Y-m-d'); ?>">
                </div>
            </div>

            <button class="btn-primary" onclick="runPreprocess()" style="width: 100%; padding: 16px; font-size: 16px;">
                Start Pre-processing
            </button>

            <div id="pp_output" class="output-box" style="display: none; margin-top: 20px;"></div>
        </div>
    </div>

    <script>
        // Session start time
        const sessionStart = Date.now();

        // Update usage stats
        function updateUsageStats() {
            fetch('?action=get_usage_stats')
                .then(r => r.json())
                .then(data => {
                    const questionsEl = document.getElementById('stat-questions');
                    const costEl = document.getElementById('stat-cost');
                    const cacheEl = document.getElementById('stat-cache');

                    // Update questions
                    const questionsPct = (data.questions_asked / <?php echo LIMITS['max_questions_per_session']; ?>) * 100;
                    questionsEl.textContent = `${data.questions_asked} / <?php echo LIMITS['max_questions_per_session']; ?>`;
                    if (questionsPct > 80) questionsEl.classList.add('danger');
                    else if (questionsPct > 60) questionsEl.classList.add('warning');

                    // Update cost
                    const costPct = (data.total_cost / data.cost_limit) * 100;
                    costEl.textContent = `$${data.total_cost.toFixed(2)} / $${data.cost_limit.toFixed(2)}`;
                    if (costPct > 80) costEl.classList.add('danger');
                    else if (costPct > 60) costEl.classList.add('warning');

                    // Update cache
                    cacheEl.textContent = data.cache_count;

                    // Update session time
                    const elapsed = Math.floor((Date.now() - sessionStart) / 60000);
                    document.getElementById('stat-time').textContent = `${elapsed}m`;

                    // Check if approaching limits
                    if (data.questions_remaining < 5) {
                        showLimitWarning(`Only ${data.questions_remaining} questions remaining in this session.`);
                    }
                    if (data.cost_remaining < 5) {
                        showLimitWarning(`Approaching cost limit: $${data.cost_remaining.toFixed(2)} remaining.`);
                    }
                })
                .catch(err => console.error('Stats update failed:', err));
        }

        function showLimitWarning(message) {
            // Only show once
            if (document.getElementById('limit-warning')) return;

            const warning = document.createElement('div');
            warning.id = 'limit-warning';
            warning.className = 'limits-info';
            warning.innerHTML = `<strong>Usage Limit Warning</strong>${message}`;
            document.querySelector('.container').insertBefore(warning, document.querySelector('.tabs'));

            setTimeout(() => warning.remove(), 10000);
        }

        // Update stats every 30 seconds
        setInterval(updateUsageStats, 30000);
        // Initial update after page load
        setTimeout(updateUsageStats, 1000);

        // Tab switching
        function switchTab(index) {
            const tabs = document.querySelectorAll('.tab');
            const contents = document.querySelectorAll('.tab-content');

            tabs.forEach((tab, i) => {
                tab.classList.toggle('active', i === index);
            });

            contents.forEach((content, i) => {
                content.classList.toggle('active', i === index);
            });

            // Auto-load cache when switching to cache tab
            if (index === 2) {
                refreshCache();
            }
        }

        // Toggle accordion
        function toggleAccordion(header) {
            const content = header.nextElementSibling;
            const isActive = content.classList.contains('active');

            content.classList.toggle('active', !isActive);
            header.querySelector('span:last-child').textContent = isActive ? '▼' : '▲';
        }

        // Helper function to show loading
        function showLoading(elementId) {
            const el = document.getElementById(elementId);
            el.style.display = 'block';
            el.innerHTML = '<div class="loading"><div class="spinner"></div>Processing...</div>';
        }

        // Helper function to get checked values
        function getCheckedValues(name) {
            const checkboxes = document.querySelectorAll(`input[name="${name}"]:checked`);
            return Array.from(checkboxes).map(cb => cb.value);
        }

        // Helper function for AJAX
        function ajax(action, data, callback) {
            const formData = new FormData();
            for (const key in data) {
                formData.append(key, data[key]);
            }

            // Create AbortController for timeout - 5 minutes for load_filings and batch_qa
            const controller = new AbortController();
            const timeoutMs = (action === 'load_filings' || action === 'batch_qa') ? 600000 : 120000; // 10 min for load/batch (vision analysis)
            const timeoutId = setTimeout(() => controller.abort(), timeoutMs);

            fetch(`?action=${action}`, {
                method: 'POST',
                body: formData,
                signal: controller.signal
            })
            .then(response => {
                clearTimeout(timeoutId);
                if (!response.ok) {
                    throw new Error(`HTTP error! status: ${response.status}`);
                }
                return response.text().then(text => {
                    try {
                        return JSON.parse(text);
                    } catch (e) {
                        console.error('Response is not JSON:', text);
                        throw new Error('Server returned invalid JSON: ' + text.substring(0, 200));
                    }
                });
            })
            .then(callback)
            .catch(error => {
                clearTimeout(timeoutId);
                console.error('AJAX Error:', error);
                alert('Error: ' + error.message);
            });
        }

        // Debounce function for delayed execution
        function debounce(func, wait) {
            let timeout;
            return function executedFunction(...args) {
                const later = () => {
                    clearTimeout(timeout);
                    func(...args);
                };
                clearTimeout(timeout);
                timeout = setTimeout(later, wait);
            };
        }

        // Update form types dynamically
        function updateFormTypes() {
            const ticker = document.getElementById('ticker').value.trim().toUpperCase();
            if (!ticker) {
                // Reset to default if empty
                const container = document.getElementById('form_types');
                container.innerHTML = `
                    <label class="checkbox-item">
                        <input type="checkbox" name="form_types" value="10-K" checked> 10-K
                    </label>
                    <label class="checkbox-item">
                        <input type="checkbox" name="form_types" value="10-Q"> 10-Q
                    </label>
                    <label class="checkbox-item">
                        <input type="checkbox" name="form_types" value="8-K"> 8-K
                    </label>
                    <label class="checkbox-item">
                        <input type="checkbox" name="form_types" value="DEF 14A"> DEF 14A
                    </label>
                    <label class="checkbox-item">
                        <input type="checkbox" name="form_types" value="S-1"> S-1
                    </label>
                `;
                return;
            }

            // Show loading state
            const container = document.getElementById('form_types');
            container.innerHTML = '<div style="padding: 20px; text-align: center; color: #1d4e89;">Loading form types...</div>';

            ajax('get_form_types', { ticker }, function(data) {
                if (data.error) {
                    container.innerHTML = `<div style="padding: 20px; color: #7a1c14;">${escapeHtml(data.error)}</div>`;
                    if (data.forms && data.forms.length > 0) {
                        // Still show default forms even if there's an error
                        data.forms.forEach(form => {
                            const label = document.createElement('label');
                            label.className = 'checkbox-item';
                            label.innerHTML = `
                                <input type="checkbox" name="form_types" value="${escapeHtml(form.value)}">
                                ${escapeHtml(form.label)}
                            `;
                            container.appendChild(label);
                        });
                    }
                } else if (data.forms && data.forms.length > 0) {
                    container.innerHTML = '';

                    data.forms.forEach(form => {
                        const label = document.createElement('label');
                        label.className = 'checkbox-item';
                        label.innerHTML = `
                            <input type="checkbox" name="form_types" value="${escapeHtml(form.value)}" ${form.selected ? 'checked' : ''}>
                            ${escapeHtml(form.label)}
                        `;
                        container.appendChild(label);
                    });
                } else {
                    container.innerHTML = '<div style="padding: 20px; color: #7a1c14;">No forms found for this ticker</div>';
                }
            });
        }

        // Update batch form types (handles multiple tickers)
        function updateBatchFormTypes() {
            const tickers = document.getElementById('batch_tickers').value.trim().toUpperCase();
            const container = document.getElementById('batch_form_types');

            if (!tickers) {
                container.innerHTML = `
                    <label class="checkbox-item">
                        <input type="checkbox" name="batch_form_types" value="10-K" checked> 10-K
                    </label>
                    <label class="checkbox-item">
                        <input type="checkbox" name="batch_form_types" value="10-Q"> 10-Q
                    </label>
                    <label class="checkbox-item">
                        <input type="checkbox" name="batch_form_types" value="8-K"> 8-K
                    </label>
                `;
                return;
            }

            container.innerHTML = '<div style="padding: 20px; text-align: center; color: #1d4e89;">Loading form types across all companies...</div>';

            // Use multi-ticker endpoint to aggregate forms across all companies
            ajax('get_form_types_multi', { tickers: tickers }, function(data) {
                if (data.error) {
                    container.innerHTML = `<div style="padding: 20px; color: #7a1c14;">${escapeHtml(data.error)}</div>`;
                } else if (data.forms && data.forms.length > 0) {
                    container.innerHTML = '';

                    data.forms.forEach(form => {
                        const label = document.createElement('label');
                        label.className = 'checkbox-item';

                        // Add title attribute to show full company list on hover
                        const title = form.companies ? 'Available for: ' + form.companies.join(', ') : '';

                        label.innerHTML = `
                            <input type="checkbox" name="batch_form_types" value="${escapeHtml(form.value)}" ${form.selected ? 'checked' : ''}>
                            <span title="${escapeHtml(title)}">${escapeHtml(form.label)}</span>
                        `;
                        container.appendChild(label);
                    });
                } else {
                    container.innerHTML = '<div style="padding: 20px; color: #7a1c14;">No forms found</div>';
                }
            });
        }

        // Update preprocess form types (handles multiple tickers)
        function updatePPFormTypes() {
            const tickers = document.getElementById('pp_tickers').value.trim().toUpperCase();
            const container = document.querySelector('#pp_form_types_container');
            if (!container) return;

            if (!tickers) {
                container.innerHTML = `
                    <label class="checkbox-item">
                        <input type="checkbox" name="pp_form_types" value="10-K" checked> 10-K
                    </label>
                    <label class="checkbox-item">
                        <input type="checkbox" name="pp_form_types" value="10-Q"> 10-Q
                    </label>
                    <label class="checkbox-item">
                        <input type="checkbox" name="pp_form_types" value="8-K"> 8-K
                    </label>
                `;
                return;
            }

            container.innerHTML = '<div style="padding: 20px; text-align: center; color: #1d4e89;">Loading form types across all companies...</div>';

            // Use multi-ticker endpoint to aggregate forms across all companies
            ajax('get_form_types_multi', { tickers: tickers }, function(data) {
                if (data.error) {
                    container.innerHTML = `<div style="padding: 20px; color: #7a1c14;">${escapeHtml(data.error)}</div>`;
                } else if (data.forms && data.forms.length > 0) {
                    container.innerHTML = '';

                    data.forms.forEach(form => {
                        const label = document.createElement('label');
                        label.className = 'checkbox-item';

                        // Add title attribute to show full company list on hover
                        const title = form.companies ? 'Available for: ' + form.companies.join(', ') : '';

                        label.innerHTML = `
                            <input type="checkbox" name="pp_form_types" value="${escapeHtml(form.value)}" ${form.selected ? 'checked' : ''}>
                            <span title="${escapeHtml(title)}">${escapeHtml(form.label)}</span>
                        `;
                        container.appendChild(label);
                    });
                } else {
                    container.innerHTML = '<div style="padding: 20px; color: #7a1c14;">No forms found</div>';
                }
            });
        }

        // Find available filings
        function findAvailableFilings() {
            const ticker = document.getElementById('ticker').value;
            const formTypes = getCheckedValues('form_types');
            const startDate = document.getElementById('start_date').value;
            const endDate = document.getElementById('end_date').value;

            if (!ticker || formTypes.length === 0) {
                alert('Please enter a ticker and select at least one form type.');
                return;
            }

            const btn = event.target;
            btn.disabled = true;
            btn.textContent = 'Searching...';

            ajax('get_available_filings', {
                ticker,
                form_types: JSON.stringify(formTypes),
                start_date: startDate,
                end_date: endDate
            }, function(data) {
                btn.disabled = false;
                btn.textContent = 'Find Available Filings';

                if (data.error) {
                    alert('Error: ' + data.error);
                    return;
                }

                const container = document.getElementById('available_filings_container');
                const filingsDiv = document.getElementById('available_filings');

                filingsDiv.innerHTML = '';

                if (data.filings && data.filings.length > 0) {
                    data.filings.forEach(filing => {
                        const label = document.createElement('label');
                        label.className = 'checkbox-item';
                        label.innerHTML = `
                            <input type="checkbox" name="selected_filings" value="${escapeHtml(filing.id)}" checked>
                            ${escapeHtml(filing.label)}
                        `;
                        filingsDiv.appendChild(label);
                    });
                    container.style.display = 'block';
                } else {
                    filingsDiv.innerHTML = '<p class="error">No filings found in the specified date range.</p>';
                    container.style.display = 'block';
                }
            });
        }

        // Load filings
        let progressInterval = null;
        let progressStartTime = null;

        function loadFilings() {
            const ticker = document.getElementById('ticker').value;
            const formTypes = getCheckedValues('form_types');
            const startDate = document.getElementById('start_date').value;
            const endDate = document.getElementById('end_date').value;
            const selectedFilings = getCheckedValues('selected_filings');

            if (!ticker || formTypes.length === 0) {
                alert('Please enter a ticker and select at least one form type.');
                return;
            }

            const btn = event.target;
            btn.disabled = true;
            btn.textContent = 'Loading...';

            // Show progress bar
            document.getElementById('load_output').style.display = 'none';
            document.getElementById('progress_container').style.display = 'block';
            progressStartTime = Date.now();

            // Start progress polling
            startProgressPolling();

            ajax('load_filings', {
                ticker,
                form_types: JSON.stringify(formTypes),
                start_date: startDate,
                end_date: endDate,
                selected_filings: JSON.stringify(selectedFilings)
            }, function(data) {
                btn.disabled = false;
                btn.textContent = 'Load Selected Filings and Start Q&A';

                // Stop progress polling
                stopProgressPolling();

                // Hide progress bar
                document.getElementById('progress_container').style.display = 'none';

                const output = document.getElementById('load_output');
                output.style.display = 'block';

                if (data.error) {
                    output.innerHTML = `<p class="error">Error: ${escapeHtml(data.error)}</p>`;
                } else if (data.success) {
                    output.innerHTML = `
                        <p class="success">${escapeHtml(data.message)}</p>
                        <p style="margin-top: 10px;"><strong>Company:</strong> ${escapeHtml(data.company)}</p>
                        <p><strong>Filings:</strong> ${escapeHtml(data.filing_info)}</p>
                        <p><strong>Documents:</strong> ${escapeHtml(String(data.num_docs))}</p>
                        <p style="margin-top: 15px; color: #1d4e89; font-weight: 600;">
                            Ready to answer questions! Scroll down to Step 4 to ask your questions.
                        </p>
                    `;

                    // Auto-scroll to Q&A section
                    setTimeout(() => {
                        const qaSection = document.getElementById('question');
                        if (qaSection) {
                            qaSection.scrollIntoView({ behavior: 'smooth', block: 'center' });
                            qaSection.focus();
                        }
                    }, 1000);
                }
            });
        }

        function startProgressPolling() {
            updateProgress(); // Call immediately
            progressInterval = setInterval(updateProgress, 1000); // Then every second
        }

        function stopProgressPolling() {
            if (progressInterval) {
                clearInterval(progressInterval);
                progressInterval = null;
            }
        }

        function updateProgress() {
            // Poll the backend for progress
            fetch('?action=get_progress')
                .then(r => r.json())
                .then(progress => {
                    const elapsed = Math.floor((Date.now() - progressStartTime) / 1000);

                    // Determine which progress bar is visible
                    let prefix = '';
                    if (document.getElementById('progress_container').style.display !== 'none') {
                        prefix = ''; // Load filings progress
                    } else if (document.getElementById('qa_progress_container').style.display !== 'none') {
                        prefix = 'qa_'; // Q&A progress
                    } else if (document.getElementById('batch_progress_container').style.display !== 'none') {
                        prefix = 'batch_'; // Batch analysis progress
                    } else {
                        return; // No progress bar visible
                    }

                    document.getElementById(prefix + 'progress_message').textContent = progress.message || 'Processing...';
                    document.getElementById(prefix + 'progress_bar').style.width = progress.percent + '%';
                    document.getElementById(prefix + 'progress_bar').textContent = progress.percent + '%';

                    // Show elapsed time and estimate
                    let timeText = `${elapsed}s elapsed`;
                    if (progress.percent > 10 && progress.percent < 100) {
                        const estimatedTotal = (elapsed / progress.percent) * 100;
                        const remaining = Math.ceil(estimatedTotal - elapsed);
                        timeText += ` • ~${remaining}s remaining`;
                    }
                    document.getElementById(prefix + 'progress_time').textContent = timeText;

                    // Show details if available
                    if (progress.details) {
                        document.getElementById(prefix + 'progress_details').textContent = progress.details;
                    }
                })
                .catch(err => console.error('Progress poll error:', err));
        }

        // Ask question
        function askQuestion() {
            const question = document.getElementById('question').value;

            if (!question.trim()) {
                alert('Please enter a question.');
                return;
            }

            const numChunks = document.getElementById('num_chunks').value;
            const keywords = document.getElementById('keywords').value;
            const showChunks = document.getElementById('show_chunks').checked;

            const btn = event.target;
            btn.disabled = true;
            btn.textContent = 'Thinking...';

            // Show progress bar
            document.getElementById('answer_output').style.display = 'none';
            document.getElementById('qa_progress_container').style.display = 'block';
            progressStartTime = Date.now();

            // Start progress polling
            startProgressPolling();

            ajax('ask_question', {
                question,
                num_chunks: numChunks,
                keywords,
                show_chunks: showChunks ? '1' : '0',
                multi: document.getElementById('multi_search').checked ? '1' : '0'
            }, function(data) {
                btn.disabled = false;
                btn.textContent = 'Ask Question';

                // Stop progress polling
                stopProgressPolling();

                // Hide progress bar
                document.getElementById('qa_progress_container').style.display = 'none';

                const output = document.getElementById('answer_output');
                output.style.display = 'block';

                if (data.error) {
                    output.innerHTML = `<p class="error">Error: ${escapeHtml(data.error)}</p>`;
                } else {
                    const searched = (data.search_queries && data.search_queries.length)
                        ? '<p class="help-text" style="margin-bottom: 12px;">Searches run: ' + data.search_queries.map(escapeHtml).join(' &middot; ') + '</p>' : '';
                    output.innerHTML = `
                        ${searched}
                        <div style="white-space: pre-wrap; line-height: 1.6;">${escapeHtml(data.answer)}</div>
                        ${data.chunks ? '<hr style="margin: 20px 0;"><pre>' + escapeHtml(data.chunks) + '</pre>' : ''}
                    `;

                    // Update history
                    updateQAHistory(data.history);

                    // Update cost
                    document.getElementById('cost_display').innerHTML = `Session Total: $${data.total_cost.toFixed(6)}`;
                }
            });
        }

        // Update Q&A history display
        function updateQAHistory(history) {
            const historyDiv = document.getElementById('qa_history');

            if (history.length === 0) {
                historyDiv.innerHTML = '<p style="text-align: center; color: #718096;">No questions asked yet</p>';
                return;
            }

            historyDiv.innerHTML = history.map((item, i) => `
                <div class="qa-item">
                    <div class="qa-question">Q${i + 1}: ${escapeHtml(item.question)}</div>
                    <div class="qa-answer">${escapeHtml(item.answer.substring(0, 200))}${item.answer.length > 200 ? '...' : ''}</div>
                </div>
            `).join('');
        }

        // Clear history
        function clearHistory() {
            if (!confirm('Clear all Q&A history?')) return;

            ajax('clear_history', {}, function(data) {
                document.getElementById('answer_output').style.display = 'none';
                document.getElementById('qa_history').innerHTML = '<p style="text-align: center; color: #718096;">No questions asked yet</p>';
                document.getElementById('cost_display').innerHTML = 'Session Total: $0.000000';
            });
        }

        // Export CSV
        function exportCSV() {
            window.location.href = '?action=export_csv';
        }

        // Refresh cache
        function refreshCache() {
            showLoading('cache_output');

            ajax('get_cache_info', {}, function(data) {
                const output = document.getElementById('cache_output');

                if (data.error) {
                    output.innerHTML = `<p class="error">Error: ${escapeHtml(data.error)}</p>`;
                } else if (data.caches && data.caches.length > 0) {
                    output.innerHTML = `
                        <p><strong>Total Cached Indexes:</strong> ${data.caches.length}</p>
                        <hr style="margin: 15px 0;">
                        ${data.caches.map(cache => `
                            <div style="margin-bottom: 20px; padding: 15px; background: white; border-radius: 8px; border: 2px solid #e1e8ed;">
                                <p><strong>Ticker:</strong> ${cache.ticker || 'Unknown'}</p>
                                <p><strong>Forms:</strong> ${cache.forms || 'N/A'}</p>
                                <p><strong>Date Range:</strong> ${cache.date_range || 'N/A'}</p>
                                <p><strong>Documents:</strong> ${cache.num_docs || 0}</p>
                                <p><strong>Size:</strong> ${cache.size || 'N/A'}</p>
                                <p><strong>Modified:</strong> ${cache.modified || 'N/A'}</p>
                            </div>
                        `).join('')}
                    `;
                } else {
                    output.innerHTML = '<p style="text-align: center; color: #718096;">No cached indexes found</p>';
                }
            });
        }

        // Run batch Q&A
        function runBatchQA() {
            const tickers = document.getElementById('batch_tickers').value;
            const formTypes = getCheckedValues('batch_form_types');
            const startDate = document.getElementById('batch_start').value;
            const endDate = document.getElementById('batch_end').value;
            const questions = document.getElementById('batch_questions').value;

            if (!tickers || formTypes.length === 0 || !questions.trim()) {
                alert('Please fill in all fields.');
                return;
            }

            const btn = event.target;
            btn.disabled = true;
            btn.textContent = 'Processing...';

            // Show progress bar
            document.getElementById('batch_output').style.display = 'none';
            document.getElementById('batch_progress_container').style.display = 'block';
            progressStartTime = Date.now();

            // Start progress polling
            startProgressPolling();

            ajax('batch_qa', {
                tickers,
                form_types: JSON.stringify(formTypes),
                start_date: startDate,
                end_date: endDate,
                questions
            }, function(data) {
                btn.disabled = false;
                btn.textContent = 'Run Batch Analysis';

                // Stop progress polling
                stopProgressPolling();

                // Hide progress bar
                document.getElementById('batch_progress_container').style.display = 'none';

                const output = document.getElementById('batch_output');
                output.style.display = 'block';

                if (data.error) {
                    output.innerHTML = `<p class="error">Error: ${escapeHtml(data.error)}</p>`;
                } else {
                    let downloadLinks = '';
                    if (data.csv_file) {
                        downloadLinks += `<a href="${escapeHtml(data.csv_file)}" class="btn-primary" download style="display: inline-block; text-decoration: none; margin-right: 10px;">Download Results CSV</a>`;
                    }
                    if (data.pdf_file) {
                        downloadLinks += `<a href="${escapeHtml(data.pdf_file)}" class="btn-primary" target="_blank" style="display: inline-block; text-decoration: none;">View AI Summary (HTML)</a>`;
                    }

                    output.innerHTML = `
                        <pre>${escapeHtml(data.log)}</pre>
                        ${downloadLinks ? `<p style="margin-top: 15px;">${downloadLinks}</p>` : ''}
                    `;
                }
            });
        }

        // Run preprocess
        function runPreprocess() {
            const tickers = document.getElementById('pp_tickers').value;
            const formTypes = getCheckedValues('pp_form_types');
            const startDate = document.getElementById('pp_start').value;
            const endDate = document.getElementById('pp_end').value;

            if (!tickers || formTypes.length === 0) {
                alert('Please enter tickers and select at least one form type.');
                return;
            }

            const btn = event.target;
            btn.disabled = true;
            btn.textContent = 'Processing...';

            showLoading('pp_output');

            ajax('preprocess', {
                tickers,
                form_types: JSON.stringify(formTypes),
                start_date: startDate,
                end_date: endDate
            }, function(data) {
                btn.disabled = false;
                btn.textContent = 'Start Pre-processing';

                const output = document.getElementById('pp_output');
                output.style.display = 'block';

                if (data.error) {
                    output.innerHTML = `<p class="error">Error: ${escapeHtml(data.error)}</p>`;
                } else {
                    output.innerHTML = `<pre>${escapeHtml(data.log)}</pre>`;
                }
            });
        }

        // Utility function to escape HTML
        function escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        }

        // Auto-load cache on page load
        window.addEventListener('load', function() {
            // Auto-update form types for default ticker
            updateFormTypes();
            updateBatchFormTypes();

            // Add real-time event listeners with debouncing (updates as you type)
            const tickerInput = document.getElementById('ticker');
            const batchTickersInput = document.getElementById('batch_tickers');
            const ppTickersInput = document.getElementById('pp_tickers');

            // Debounced update functions (wait 800ms after user stops typing)
            const debouncedUpdateFormTypes = debounce(updateFormTypes, 800);
            const debouncedUpdateBatchFormTypes = debounce(updateBatchFormTypes, 800);
            const debouncedUpdatePPFormTypes = debounce(updatePPFormTypes, 800);

            // Attach listeners
            tickerInput.addEventListener('input', debouncedUpdateFormTypes);
            batchTickersInput.addEventListener('input', debouncedUpdateBatchFormTypes);
            ppTickersInput.addEventListener('input', debouncedUpdatePPFormTypes);
        });
    </script>
</body>
</html>
