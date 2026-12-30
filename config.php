<?php
/**
 * Configuration and Usage Limits for SEC Filing Analyzer
 */

// ============================================================================
// USAGE LIMITS
// ============================================================================

define('LIMITS', [
    // Filing limits
    'max_filings_per_company' => 20,        // Max filings to process per company
    'max_companies_per_batch' => 10,        // Max companies in batch mode
    'max_date_range_days' => 1095,          // Max 3 years of data (365 * 3)
    'max_forms_per_query' => 3,             // Max form types to select at once

    // Query limits
    'max_questions_per_session' => 50,      // Max Q&A queries per session
    'max_batch_questions' => 20,            // Max questions in batch mode
    'max_chunks_per_query' => 60,           // Max context chunks (higher = more expensive)
    'default_chunks' => 40,                 // Default chunks to retrieve

    // Cache limits
    'max_cache_size_mb' => 5000,            // Max total cache size (5GB)
    'max_index_size_mb' => 500,             // Max single index size (500MB)
    'cache_ttl_days' => 30,                 // Auto-delete caches older than 30 days

    // Cost limits (estimated, in USD)
    'max_cost_per_session' => 50.00,       // Max estimated cost per session
    'max_cost_per_query' => 5.00,          // Max estimated cost per single query
    'warn_cost_threshold' => 10.00,        // Warn user at this cost level

    // Rate limits (prevent rapid-fire abuse)
    'rate_limit_window_seconds' => 60,     // Time window for rate limiting
    'max_requests_per_window' => 30,       // Max requests in window
    'min_seconds_between_batch' => 5,      // Cooldown between batch operations

    // Processing limits
    'max_execution_time' => 600,           // 10 minutes per request (increased for vision analysis)
    'max_memory_mb' => 2048,               // 2GB memory limit
    'max_filing_size_mb' => 50,            // Skip filings larger than 50MB
    'max_total_text_mb' => 100,            // Max combined text size before chunking
]);

// ============================================================================
// FEATURE FLAGS
// ============================================================================

define('FEATURES', [
    'enable_batch_mode' => true,           // Allow batch processing
    'enable_preprocessing' => true,        // Allow pre-processing multiple companies
    'enable_cache' => true,                // Enable caching (disable for testing)
    'enable_cost_tracking' => true,        // Track and display costs
    'enable_export' => true,               // Allow CSV export
    'show_debug_info' => false,            // Show debug info in UI (dev only)
    'enable_enhanced_extraction' => true,  // Use enhanced extraction (XBRL, tables, metadata)
    'enable_pdf_extraction' => true,       // Extract text from PDF exhibits (needs pdftotext from poppler-utils or smalot/pdfparser)
    'enable_vision_analysis' => true,      // Describe charts/images in exhibits with a vision model (only active when VISION_API_URL is set; slower, more expensive)
]);

// ============================================================================
// VALIDATION FUNCTIONS
// ============================================================================

function validate_date_range($start_date, $end_date) {
    $start = strtotime($start_date);
    $end = strtotime($end_date);
    $diff_days = ($end - $start) / 86400;

    if ($diff_days > LIMITS['max_date_range_days']) {
        throw new Exception("Date range exceeds maximum of " . LIMITS['max_date_range_days'] . " days (" . round(LIMITS['max_date_range_days']/365, 1) . " years)");
    }

    if ($diff_days < 0) {
        throw new Exception("Start date must be before end date");
    }

    return true;
}

function validate_ticker_list($tickers_input) {
    $tickers = array_map('trim', array_filter(explode(',', strtoupper($tickers_input))));

    if (empty($tickers)) {
        throw new Exception("No tickers provided");
    }

    if (count($tickers) > LIMITS['max_companies_per_batch']) {
        throw new Exception("Too many companies. Maximum: " . LIMITS['max_companies_per_batch']);
    }

    // Validate ticker format (basic)
    foreach ($tickers as $ticker) {
        if (!preg_match('/^[A-Z0-9\.\-]{1,10}$/', $ticker)) {
            throw new Exception("Invalid ticker format: $ticker");
        }
    }

    return $tickers;
}

function validate_form_types($form_types) {
    if (empty($form_types)) {
        throw new Exception("No form types selected");
    }

    if (count($form_types) > LIMITS['max_forms_per_query']) {
        throw new Exception("Too many form types. Maximum: " . LIMITS['max_forms_per_query']);
    }

    // Whitelist of allowed form types
    $allowed_forms = [
        '10-K', '10-Q', '8-K', '20-F', '6-K',
        'DEF 14A', 'S-1', 'F-1', 'S-3', 'S-4',
        '13D', '13G', '424B', 'F-3', 'F-4'
    ];

    foreach ($form_types as $form) {
        if (!in_array($form, $allowed_forms)) {
            throw new Exception("Invalid form type: $form");
        }
    }

    return true;
}

function check_session_limits() {
    // Check question count
    $question_count = count($_SESSION['qa_history'] ?? []);
    if ($question_count >= LIMITS['max_questions_per_session']) {
        throw new Exception("Session limit reached. Maximum questions per session: " . LIMITS['max_questions_per_session']);
    }

    // Check cost limit
    if (FEATURES['enable_cost_tracking']) {
        $total_cost = $_SESSION['total_cost'] ?? 0;
        if ($total_cost >= LIMITS['max_cost_per_session']) {
            throw new Exception("Session cost limit reached: $" . number_format($total_cost, 2) . " / $" . LIMITS['max_cost_per_session']);
        }
    }

    return true;
}

function check_cache_size() {
    if (!FEATURES['enable_cache']) return true;

    $total_size = 0;
    $files = glob(INDEX_DIR . '/*.json');

    foreach ($files as $file) {
        $total_size += filesize($file);
    }

    $total_size_mb = $total_size / 1024 / 1024;

    if ($total_size_mb > LIMITS['max_cache_size_mb']) {
        // Auto-cleanup old caches
        cleanup_old_caches();

        // Re-check
        $total_size = 0;
        foreach (glob(INDEX_DIR . '/*.json') as $file) {
            $total_size += filesize($file);
        }
        $total_size_mb = $total_size / 1024 / 1024;

        if ($total_size_mb > LIMITS['max_cache_size_mb']) {
            throw new Exception("Cache storage limit reached. Please contact administrator.");
        }
    }

    return true;
}

function cleanup_old_caches() {
    $cutoff = time() - (LIMITS['cache_ttl_days'] * 86400);
    $files = glob(INDEX_DIR . '/*');

    foreach ($files as $file) {
        if (filemtime($file) < $cutoff) {
            @unlink($file);
        }
    }
}

function check_rate_limit() {
    $now = time();
    $window = LIMITS['rate_limit_window_seconds'];

    if (!isset($_SESSION['rate_limit_requests'])) {
        $_SESSION['rate_limit_requests'] = [];
    }

    // Remove old requests outside the window
    $_SESSION['rate_limit_requests'] = array_filter(
        $_SESSION['rate_limit_requests'],
        function($timestamp) use ($now, $window) {
            return ($now - $timestamp) < $window;
        }
    );

    // Check limit
    if (count($_SESSION['rate_limit_requests']) >= LIMITS['max_requests_per_window']) {
        throw new Exception("Rate limit exceeded. Please wait a moment before trying again.");
    }

    // Add current request
    $_SESSION['rate_limit_requests'][] = $now;

    return true;
}

function get_usage_stats() {
    return [
        'questions_asked' => count($_SESSION['qa_history'] ?? []),
        'questions_remaining' => LIMITS['max_questions_per_session'] - count($_SESSION['qa_history'] ?? []),
        'total_cost' => $_SESSION['total_cost'] ?? 0,
        'cost_limit' => LIMITS['max_cost_per_session'],
        'cost_remaining' => LIMITS['max_cost_per_session'] - ($_SESSION['total_cost'] ?? 0),
        'cache_count' => count(glob(INDEX_DIR . '/*.json')),
    ];
}
