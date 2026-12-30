<?php
/**
 * PDF Exhibit Extraction for SEC Filings
 * Extracts text from PDF exhibits linked in SEC filings
 *
 * Requires: smalot/pdfparser library
 * Install: composer require smalot/pdfparser
 */

// Check if PDF extraction is available (either composer library or pdftotext)
function pdf_extraction_available() {
    // Check for composer library first
    if (class_exists('Smalot\PdfParser\Parser')) {
        return true;
    }

    // Check for system pdftotext command
    exec('which pdftotext 2>/dev/null', $output, $return_code);
    return $return_code === 0;
}

function pdf_extraction_method() {
    if (class_exists('Smalot\PdfParser\Parser')) {
        return 'composer';
    }
    exec('which pdftotext 2>/dev/null', $output, $return_code);
    if ($return_code === 0) {
        return 'pdftotext';
    }
    return 'none';
}

// ============================================================================
// PDF LINK DISCOVERY
// ============================================================================

function find_pdf_links($html_content, $base_url) {
    /**
     * Find all PDF links in the filing HTML
     *
     * @param string $html_content HTML content of the filing
     * @param string $base_url Base URL for constructing full URLs
     * @return array Array of PDF links with metadata
     */
    $pdf_links = [];

    $dom = new DOMDocument();
    @$dom->loadHTML($html_content, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($dom);

    // Find all links
    $links = $xpath->query('//a[@href]');

    foreach ($links as $link) {
        $href = $link->getAttribute('href');

        // Check if it's a PDF
        if (stripos($href, '.pdf') === false) {
            continue;
        }

        // Construct full URL
        $full_url = construct_pdf_url($base_url, $href);

        // Get link text (exhibit number/description)
        $link_text = trim($link->textContent);

        // Try to find context (parent element text)
        $parent = $link->parentNode;
        $context = $parent ? substr(trim($parent->textContent), 0, 200) : '';

        // Try to determine exhibit type
        $exhibit_type = determine_exhibit_type($link_text, $context);

        $pdf_links[] = [
            'url' => $full_url,
            'text' => $link_text,
            'context' => $context,
            'type' => $exhibit_type,
            'filename' => basename(parse_url($full_url, PHP_URL_PATH))
        ];
    }

    return $pdf_links;
}

function construct_pdf_url($base_url, $href) {
    /**
     * Construct full URL for PDF from base URL and href
     *
     * @param string $base_url Base URL of the filing
     * @param string $href Href attribute from the link
     * @return string Full URL
     */
    // Already absolute URL
    if (preg_match('/^https?:\/\//', $href)) {
        return $href;
    }

    // Absolute path from SEC domain
    if (strpos($href, '/') === 0) {
        return 'https://www.sec.gov' . $href;
    }

    // Relative path - construct from base URL
    $base_parts = parse_url($base_url);
    $base_path = dirname($base_parts['path']);

    return $base_parts['scheme'] . '://' . $base_parts['host'] . $base_path . '/' . $href;
}

function determine_exhibit_type($link_text, $context) {
    /**
     * Determine the type of exhibit from link text and context
     *
     * @param string $link_text Text of the link
     * @param string $context Surrounding context
     * @return string Exhibit type
     */
    $combined = strtolower($link_text . ' ' . $context);

    // Financial exhibits (high priority)
    if (preg_match('/financial|schedule|statement|balance|income|cash flow/i', $combined)) {
        return 'financial';
    }

    // Certifications (usually not needed)
    if (preg_match('/certification|certify|302|906/i', $combined)) {
        return 'certification';
    }

    // Contracts and agreements
    if (preg_match('/agreement|contract|amendment|exhibit 10/i', $combined)) {
        return 'contract';
    }

    // Subsidiaries list
    if (preg_match('/subsidiaries|exhibit 21/i', $combined)) {
        return 'subsidiaries';
    }

    // Consent letters
    if (preg_match('/consent|exhibit 23/i', $combined)) {
        return 'consent';
    }

    // Code of ethics
    if (preg_match('/code of ethics|exhibit 14/i', $combined)) {
        return 'ethics';
    }

    return 'other';
}

// ============================================================================
// PDF DOWNLOADING
// ============================================================================

function download_pdf($pdf_url, $max_size_mb = 10) {
    /**
     * Download a PDF file from URL
     *
     * @param string $pdf_url URL of the PDF
     * @param int $max_size_mb Maximum file size in MB
     * @return string|null PDF content or null on failure
     */
    $debug_log = DATA_DIR . '/debug.log';

    try {
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Downloading PDF: $pdf_url\n", FILE_APPEND);

        // Use make_request from functions.php
        $response = make_request($pdf_url, 'GET');

        if ($response['code'] !== 200) {
            file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   WARNING: HTTP {$response['code']} for PDF\n", FILE_APPEND);
            return null;
        }

        $content = $response['body'];
        $size_mb = strlen($content) / 1024 / 1024;

        // Check size limit
        if ($size_mb > $max_size_mb) {
            file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   WARNING: PDF too large (" . number_format($size_mb, 2) . " MB), skipping\n", FILE_APPEND);
            return null;
        }

        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Downloaded PDF: " . number_format($size_mb, 2) . " MB\n", FILE_APPEND);

        return $content;

    } catch (Exception $e) {
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   ERROR downloading PDF: {$e->getMessage()}\n", FILE_APPEND);
        return null;
    }
}

// ============================================================================
// PDF TEXT EXTRACTION
// ============================================================================

function extract_text_from_pdf($pdf_content) {
    /**
     * Extract text from PDF content
     * Tries multiple methods: composer library, pdftotext command
     *
     * @param string $pdf_content Binary PDF content
     * @return string|null Extracted text or null on failure
     */
    if (!pdf_extraction_available()) {
        return null;
    }

    $debug_log = DATA_DIR . '/debug.log';
    $method = pdf_extraction_method();

    try {
        if ($method === 'composer') {
            // Use smalot/pdfparser
            file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Using composer PDF parser\n", FILE_APPEND);

            $parser = new \Smalot\PdfParser\Parser();
            $pdf = $parser->parseContent($pdf_content);

            // Extract text
            $text = $pdf->getText();

            // Clean up text
            $text = clean_text($text);

            file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Extracted " . number_format(strlen($text)) . " bytes from PDF (composer)\n", FILE_APPEND);

            return $text;

        } elseif ($method === 'pdftotext') {
            // Use system pdftotext command
            file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Using pdftotext command\n", FILE_APPEND);

            // Create temp files
            $temp_pdf = tempnam(sys_get_temp_dir(), 'sec_pdf_');
            $temp_txt = $temp_pdf . '.txt';

            file_put_contents($temp_pdf, $pdf_content);

            // Extract text using pdftotext (-layout preserves formatting)
            $command = "/usr/bin/pdftotext -layout " . escapeshellarg($temp_pdf) . " " . escapeshellarg($temp_txt) . " 2>/dev/null";
            exec($command, $output, $return_code);

            if ($return_code === 0 && file_exists($temp_txt)) {
                $text = file_get_contents($temp_txt);
                $text = clean_text($text);

                // Cleanup
                @unlink($temp_pdf);
                @unlink($temp_txt);

                file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Extracted " . number_format(strlen($text)) . " bytes from PDF (pdftotext)\n", FILE_APPEND);

                return $text;
            }

            // Cleanup on failure
            @unlink($temp_pdf);
            @unlink($temp_txt);

            return null;
        }

        return null;

    } catch (Exception $e) {
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   ERROR extracting PDF text: {$e->getMessage()}\n", FILE_APPEND);
        return null;
    }
}

// ============================================================================
// MAIN EXHIBIT EXTRACTION
// ============================================================================

function extract_pdf_exhibits($html_content, $filing_url, $options = []) {
    /**
     * Extract text from PDF exhibits in a filing
     *
     * @param string $html_content HTML content of the filing
     * @param string $filing_url URL of the filing (for constructing PDF URLs)
     * @param array $options Configuration options
     * @return string Formatted text from all PDF exhibits
     */
    $debug_log = DATA_DIR . '/debug.log';

    // Default options
    $defaults = [
        'max_exhibits' => 10,              // Maximum number of PDFs to process
        'max_pdf_size_mb' => 10,           // Max size per PDF
        'include_certifications' => false,  // Skip certification PDFs (usually not useful)
        'include_consent' => false,         // Skip consent letters
        'prioritize_financial' => true,     // Process financial exhibits first
    ];

    $options = array_merge($defaults, $options);

    // Check if PDF extraction is available
    if (!pdf_extraction_available()) {
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] WARNING: PDF extraction not available (smalot/pdfparser not installed)\n", FILE_APPEND);
        return "";
    }

    file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "] Finding PDF exhibits...\n", FILE_APPEND);

    // Find PDF links
    $pdf_links = find_pdf_links($html_content, $filing_url);

    if (empty($pdf_links)) {
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   No PDF exhibits found\n", FILE_APPEND);
        return "";
    }

    file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Found " . count($pdf_links) . " PDF links\n", FILE_APPEND);

    // Filter PDFs based on options
    $filtered_pdfs = [];
    foreach ($pdf_links as $pdf) {
        // Skip certifications if not wanted
        if (!$options['include_certifications'] && $pdf['type'] === 'certification') {
            continue;
        }

        // Skip consent letters if not wanted
        if (!$options['include_consent'] && $pdf['type'] === 'consent') {
            continue;
        }

        $filtered_pdfs[] = $pdf;
    }

    // Prioritize financial exhibits
    if ($options['prioritize_financial']) {
        usort($filtered_pdfs, function($a, $b) {
            $priority = ['financial' => 1, 'subsidiaries' => 2, 'contract' => 3, 'other' => 4];
            $a_priority = $priority[$a['type']] ?? 5;
            $b_priority = $priority[$b['type']] ?? 5;
            return $a_priority - $b_priority;
        });
    }

    // Limit number of PDFs
    $filtered_pdfs = array_slice($filtered_pdfs, 0, $options['max_exhibits']);

    file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Processing " . count($filtered_pdfs) . " PDFs after filtering\n", FILE_APPEND);

    // Extract text from each PDF
    $exhibit_texts = [];
    $processed_count = 0;

    foreach ($filtered_pdfs as $pdf) {
        $processed_count++;

        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   [{$processed_count}/" . count($filtered_pdfs) . "] Processing: {$pdf['filename']}\n", FILE_APPEND);

        // Download PDF
        $pdf_content = download_pdf($pdf['url'], $options['max_pdf_size_mb']);

        if ($pdf_content === null) {
            continue;
        }

        // Extract text
        $text = extract_text_from_pdf($pdf_content);

        if ($text === null || empty($text)) {
            file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   WARNING: No text extracted from {$pdf['filename']}\n", FILE_APPEND);
            continue;
        }

        // Format exhibit section
        $exhibit_section = [];
        $exhibit_section[] = "\n" . str_repeat("=", 80);
        $exhibit_section[] = "PDF EXHIBIT: {$pdf['text']}";
        $exhibit_section[] = "Filename: {$pdf['filename']}";
        $exhibit_section[] = "Type: {$pdf['type']}";
        $exhibit_section[] = str_repeat("-", 80);
        $exhibit_section[] = $text;
        $exhibit_section[] = str_repeat("=", 80);

        $exhibit_texts[] = implode("\n", $exhibit_section);

        // Rate limiting - be nice to SEC servers
        usleep(200000); // 200ms delay between PDFs
    }

    if (empty($exhibit_texts)) {
        file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   No text extracted from any PDFs\n", FILE_APPEND);
        return "";
    }

    file_put_contents($debug_log, "[" . date('Y-m-d H:i:s') . "]   Successfully extracted text from " . count($exhibit_texts) . " PDFs\n", FILE_APPEND);

    // Combine all exhibits
    $header = "\nPDF EXHIBITS:\n" . str_repeat("=", 80) . "\n";
    return $header . implode("\n\n", $exhibit_texts);
}

// ============================================================================
// INTEGRATION HELPER
// ============================================================================

function should_extract_pdfs($form_type) {
    /**
     * Determine if PDF extraction should be enabled for this form type
     *
     * @param string $form_type Form type (10-K, 10-Q, etc.)
     * @return bool True if PDFs should be extracted
     */
    // Extract PDFs for major annual/quarterly reports
    $extract_for = ['10-K', '10-Q', '20-F', '6-K', 'DEF 14A', 'S-1', 'F-1'];

    return in_array($form_type, $extract_for);
}

function get_pdf_extraction_options($form_type) {
    /**
     * Get appropriate PDF extraction options for form type
     *
     * @param string $form_type Form type
     * @return array Options array
     */
    // Conservative defaults
    $options = [
        'max_exhibits' => 5,
        'max_pdf_size_mb' => 10,
        'include_certifications' => false,
        'include_consent' => false,
        'prioritize_financial' => true,
    ];

    // More aggressive for 10-K and 20-F (annual reports)
    if (in_array($form_type, ['10-K', '20-F'])) {
        $options['max_exhibits'] = 10;
        $options['max_pdf_size_mb'] = 15;
    }

    // Less aggressive for quarterly reports
    if (in_array($form_type, ['10-Q', '6-K'])) {
        $options['max_exhibits'] = 5;
    }

    return $options;
}
