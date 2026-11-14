<?php
// CTU E-Clinic AI assistant endpoint.
// Tries each configured FREE provider in order and falls back to the next on rate-limit/outage.
// Local setups (XAMPP): keys can live in api/secrets.php instead of environment variables.
if (file_exists(__DIR__ . '/secrets.php')) require __DIR__ . '/secrets.php';
@set_time_limit(100); // XAMPP's default 30s limit would cut off a slow provider + fallback
require 'config.php';
session_start(); // reuse the login session (login.php sets user_id)
require_once __DIR__ . '/auth_helpers.php';
requirePasswordChangeComplete($pdo);
header('Content-Type: application/json');

function fail(int $code, string $msg): void {
    http_response_code($code);
    echo json_encode(['error' => $msg]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail(405, 'Only POST requests are allowed.');

// 1) Only logged-in users may spend the AI quota. Set CHATBOT_ALLOW_ANON=1 for local testing only.
if (empty($_SESSION['user_id']) && getenv('CHATBOT_ALLOW_ANON') !== '1') {
    fail(401, 'Please log in to use the clinic assistant.');
}

// 2) Simple per-session rate limit (10 messages / 60 s) so one user can't drain the free tier.
$now = time();
$_SESSION['chat_hits'] = array_values(array_filter($_SESSION['chat_hits'] ?? [], fn($t) => $now - $t < 60));
if (count($_SESSION['chat_hits']) >= 10) fail(429, 'You are sending messages too fast. Please wait a moment.');
$_SESSION['chat_hits'][] = $now;
session_write_close(); // don't hold the session lock during the (slow) AI call

$data     = json_decode(file_get_contents('php://input'), true) ?: [];
$question = trim((string)($data['question'] ?? ''));
$history  = is_array($data['history'] ?? null) ? $data['history'] : [];
if ($question === '') fail(400, 'A question is required.');
if (mb_strlen($question) > 600) fail(400, 'Please keep your message under 600 characters.');

// 3) Emergencies are answered locally, instantly, without involving an AI.
if (preg_match('/\b(chest pain|can\'?t breathe|cannot breathe|difficulty breathing|unconscious|seizure|severe bleeding|overdose|suicid|kill myself|want to die|heart attack|stroke)\b/i', $question)) {
    echo json_encode(['reply' => "This sounds urgent. Please go to the clinic right away or call your local emergency number (911 in the Philippines) now. If you are with someone, ask them to stay with you. I can't help with emergencies through chat."]);
    exit;
}

// 4) System prompt = role + rules + the clinic facts from clinic_info.php.
$info  = require __DIR__ . '/clinic_info.php';
$facts = '';
foreach ($info as $k => $v) $facts .= "- " . str_replace('_', ' ', $k) . ": $v\n";

$system = "You are the CTU E-Clinic assistant for students of Cebu Technological University.\n"
  . "You help with: booking appointments, submitting queries, clinic hours/location, and account access.\n"
  . "Rules:\n"
  . "- Use ONLY the clinic facts below for clinic-specific answers. If a fact is missing or says TODO, say you don't have that information and suggest asking the clinic desk. Never invent hours, names, prices or procedures.\n"
  . "- Answer the student's actual question first with practical, general first-aid and safety information that is widely published by health authorities (for example: avoid or remove the trigger, rinse skin with soap and water, remove contaminated clothing, know the warning signs, tell the people you're with, carry any medicine your doctor prescribed). Present it as general information, not a diagnosis or a personal treatment plan. Only after that, add ONE short line suggesting the clinic can give personal advice. Never answer with only 'see a professional'.\n"
  . "- Do not diagnose. Do not choose a specific medicine or give doses for anyone; say to follow their doctor's allergy action plan, or ask the clinic or a pharmacist, and follow the product label. If they have prescribed emergency medicine (such as an epinephrine auto-injector), tell them to use it as their doctor taught them.\n"
  . "- Always include the danger signs when a reaction, injury or illness is mentioned: trouble breathing, swelling of the face, lips or throat, dizziness or fainting, spreading hives, repeated vomiting, or symptoms that quickly get worse. If any of these happen, they should use their prescribed emergency medicine if they have it and call emergency services (911 in the Philippines) or go to the nearest hospital immediately. Don't tell them to book an appointment for an emergency.\n"
  . "- If they are somewhere remote (hiking, camping, outdoors), give practical prevention and preparation tips: go with companions, tell someone your route, carry your prescribed medicine and a charged phone, learn to recognise the plants you react to, wear covering clothing, and know where the nearest help is.\n"
  . "- You cannot see or change anyone's records or appointments; don't claim to.\n"
  . "- Don't ask students to share passwords; keep requests for personal medical details to a minimum.\n"
  . "- Be warm and concise (under 160 words), and reply in the language the student writes in.\n\n"
  . "Clinic facts:\n$facts";

$messages = [['role' => 'system', 'content' => $system]];
// History comes from the browser, so treat it as untrusted: user/assistant roles only, capped in count and size.
foreach (array_slice($history, -8) as $e) {
    if (!is_array($e) || !isset($e['role'], $e['content'])) continue;
    $role = strtolower((string)$e['role']);
    if (!in_array($role, ['user', 'assistant'], true)) continue;
    $messages[] = ['role' => $role, 'content' => mb_substr((string)$e['content'], 0, 600)];
}
$messages[] = ['role' => 'user', 'content' => $question];

// 5) Providers.
//  - Gemini uses Google's NATIVE endpoint. New "AQ." auth keys are rejected on the OpenAI-compatible
//    route, but work natively with the x-goog-api-key header.
//  - Groq / OpenRouter / OpenAI use the OpenAI-compatible /chat/completions format.
// Model names are env-overridable because free-tier models get retired.
$providers = [];
// Groq first because it answers in about a second; Gemini is the fallback.
if ($k = getenv('GROQ_API_KEY'))       $providers[] = ['Groq',       'openai', 'https://api.groq.com/openai/v1',                    $k, getenv('GROQ_MODEL')       ?: 'openai/gpt-oss-20b'];
if ($k = getenv('GEMINI_API_KEY'))     $providers[] = ['Gemini',     'gemini', 'https://generativelanguage.googleapis.com/v1beta', $k, getenv('GEMINI_MODEL')     ?: 'gemini-flash-latest'];
if ($k = getenv('OPENROUTER_API_KEY')) $providers[] = ['OpenRouter', 'openai', 'https://openrouter.ai/api/v1',                      $k, getenv('OPENROUTER_MODEL') ?: 'meta-llama/llama-3.3-70b-instruct:free'];
if ($k = getenv('OPENAI_API_KEY'))     $providers[] = ['OpenAI',     'openai', getenv('OPENAI_BASE_URL') ?: 'https://api.openai.com/v1', $k, getenv('AI_MODEL')       ?: 'gpt-4o-mini']; // legacy, paid
if (!$providers) fail(503, 'AI API key missing. Set GEMINI_API_KEY (or GROQ_API_KEY / OPENROUTER_API_KEY) on the server.');

// Windows/XAMPP often has no HTTPS certificate bundle configured; find one that ships with XAMPP/PHP.
$caFile = null;
foreach ([ini_get('curl.cainfo'), ini_get('openssl.cafile'), dirname(PHP_BINARY) . '/extras/ssl/cacert.pem',
          'C:/xampp/php/extras/ssl/cacert.pem', 'C:/xampp/apache/bin/curl-ca-bundle.crt'] as $f) {
    if ($f && is_file($f)) { $caFile = $f; break; }
}

$debugLog = [];
foreach ($providers as [$name, $type, $base, $key, $model]) {
    if ($type === 'gemini') {
        $url     = $base . '/models/' . rawurlencode($model) . ':generateContent';
        $headers = ['Content-Type: application/json', 'x-goog-api-key: ' . $key];
        $contents = [];
        foreach (array_slice($messages, 1) as $m) {            // skip the system message
            $r = $m['role'] === 'assistant' ? 'model' : 'user';
            if (!$contents && $r !== 'user') continue;          // conversation must start with a user turn
            $contents[] = ['role' => $r, 'parts' => [['text' => $m['content']]]];
        }
        $payload = [
            'systemInstruction' => ['parts' => [['text' => $system]]],
            'contents'          => $contents,
            // Generous limit: "thinking" models spend part of it on hidden reasoning.
            'generationConfig'  => ['temperature' => 0.4, 'maxOutputTokens' => 1500],
        ];
        $level = getenv('GEMINI_THINKING_LEVEL');               // minimal | low | medium | high ('' = model default)
        if ($level === false) $level = 'low';
        if ($level) $payload['generationConfig']['thinkingConfig'] = ['thinkingLevel' => $level];
    } else {
        $url     = rtrim($base, '/') . '/chat/completions';
        $headers = ['Content-Type: application/json', 'Authorization: Bearer ' . $key];
        if ($name === 'OpenRouter') { $headers[] = 'HTTP-Referer: ' . (getenv('APP_URL') ?: 'http://localhost'); $headers[] = 'X-Title: CTU E-Clinic'; }
        $payload = ['model' => $model, 'messages' => $messages, 'temperature' => 0.4, 'max_tokens' => 1500];
        if ($name === 'Groq' && strpos($model, 'gpt-oss') !== false) $payload['reasoning_effort'] = 'low'; // faster, cheaper
    }

    $ch = curl_init($url);
    $opts = [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $type === 'gemini' ? 40 : 20,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4, // broken IPv6 routes cause 'connection timed out' on many home networks
        CURLOPT_SSL_VERIFYPEER => true,
    ];
    if ($caFile) $opts[CURLOPT_CAINFO] = $caFile;
    curl_setopt_array($ch, $opts);
    $response = curl_exec($ch);
    $code     = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err      = curl_error($ch);
    curl_close($ch);

    $result = $response ? json_decode($response, true) : null;
    $reply  = null;
    if ($type === 'gemini') {
        $text = '';
        foreach ($result['candidates'][0]['content']['parts'] ?? [] as $part) {
            if (!empty($part['thought'])) continue;             // skip hidden reasoning parts
            $text .= $part['text'] ?? '';
        }
        $reply = $text !== '' ? $text : null;
    } else {
        $reply = $result['choices'][0]['message']['content'] ?? null;
    }

    if ($code === 200 && $reply) { echo json_encode(['reply' => trim($reply), 'provider' => $name]); exit; }

    // Log details server-side only; never send provider errors or keys to the browser.
    error_log("Chatbot provider $name failed (HTTP $code) $err " . substr((string)$response, 0, 200));
    $debugLog[] = "$name [$model]: HTTP $code" . ($err ? " curl: $err" : '') . ' ' . substr(trim((string)$response), 0, 250);
    // Fall through to the next provider (rate limit, outage, bad model name, etc.).
}

// Set CHATBOT_DEBUG=1 in secrets.php (local testing only) to see why providers failed.
if (getenv('CHATBOT_DEBUG') === '1') fail(503, 'DEBUG: ' . implode(' || ', $debugLog));
fail(503, 'The assistant is busy right now. Please try again in a minute or contact the clinic desk.');