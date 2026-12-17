<?php

use LimeSurvey\PluginManager\PluginBase;

/**
 * AutoWebhook for LimeSurvey 6 and 7
 *
 * Fires a configurable HTTP webhook after a survey response is submitted.
 * Supports global and per-survey configuration, optional response data payload,
 * and optional API key header authentication for endpoint authorization.
 *
 * @author      Lucas Buchwald
 * @license     GPL-3.0-or-later
 */
class AutoWebhook extends PluginBase
{
    /** @var string Plugin storage type */
    protected $storage = 'DbStorage';

    /** @var string Plugin display name */
    static protected $name = 'AutoWebhook';

    /** @var string Plugin description */
    static protected $description = 'Fires an HTTP webhook after a survey is completed.';

    /**
     * Global plugin settings.
     * Built during plugin load in init() to allow runtime translation.
     *
     * @var array<string, array<string, mixed>>
     */
    protected $settings = [];

    // -------------------------------------------------------------------------
    // Bootstrap
    // -------------------------------------------------------------------------

    /**
     * Register all event subscriptions.
     *
     * @return void
     */
    public function init(): void
    {
        $this->settings = $this->buildGlobalSettings();
        $this->subscribe('afterSurveyComplete');
        $this->subscribe('beforeSurveySettings');
        $this->subscribe('newSurveySettings');
    }

    /**
     * Build translatable global plugin settings.
     *
     * @return array<string, array<string, mixed>>
     */
    private function buildGlobalSettings(): array
    {
        return [
            'webhook_url' => [
                'type' => 'string',
                'label' => $this->t('Default Webhook URL'),
                'help' => $this->t('The URL that will receive the POST request when a survey is completed.'),
                'default' => '',
            ],
            'http_method' => [
                'type' => 'select',
                'label' => $this->t('HTTP Method'),
                'options' => [
                    'POST' => 'POST',
                    'GET' => 'GET',
                ],
                'default' => 'POST',
                'help' => $this->t('HTTP method used when calling the webhook.'),
            ],
            'secret_key' => [
                'type' => 'password',
                'label' => $this->t('API Key'),
                'help' => $this->t('Optional. If set, each request includes the x-limesurvey-header-auth header with this value.'),
                'default' => '',
            ],
            'include_responses' => [
                'type' => 'select',
                'label' => $this->t('Include response data'),
                'options' => [
                    '1' => $this->t('Enabled'),
                    '0' => $this->t('Disabled'),
                ],
                'help' => $this->t('When enabled, the full response answers are included in the webhook payload.'),
                'default' => '0',
            ],
            'include_assessment_score' => [
                'type' => 'select',
                'label' => $this->t('Include assessment score'),
                'options' => [
                    '1' => $this->t('Enabled'),
                    '0' => $this->t('Disabled'),
                ],
                'help' => $this->t('When enabled, the assessment score (if available) is included in the webhook payload.'),
                'default' => '0',
            ],
            'timeout_seconds' => [
                'type' => 'int',
                'label' => $this->t('Request timeout (seconds)'),
                'help' => $this->t('Maximum number of seconds to wait for the webhook endpoint to respond.'),
                'default' => 10,
            ],
            'log_level' => [
                'type' => 'select',
                'label' => $this->t('Log level'),
                'options' => [
                    'ERROR' => $this->t('Errors only'),
                    'WARNING' => $this->t('Warnings and errors'),
                    'TRACE' => $this->t('Verbose (trace, warnings, errors)'),
                ],
                'help' => $this->t('Controls which plugin log messages are written to plugin.log.'),
                'default' => 'WARNING',
            ],
        ];
    }

    /**
     * Translate a plugin string.
     *
     * @param string $message Source message
     *
     * @return string
     */
    private function t(string $message): string
    {
        if (method_exists($this, 'gT')) {
            return (string) $this->gT($message);
        }

        return $message;
    }

    // -------------------------------------------------------------------------
    // Event handlers
    // -------------------------------------------------------------------------

    /**
     * Called after a survey response has been saved.
     * Reads per-survey (or global) settings and dispatches the webhook.
     *
     * @return void
     */
    public function afterSurveyComplete(): void
    {
        $event = $this->event;
        $surveyId = (int) $event->get('surveyId');

        // LimeSurvey also fires this event in preview mode without a saved response.
        $responseId = (int) $event->get('responseId');
        if ($surveyId <= 0 || $responseId <= 0) {
            return;
        }

        // Preserve the 1.x default when no survey setting exists.
        $isActive = (bool) $this->get('enabled', 'Survey', $surveyId, true);
        if (!$isActive) {
            return;
        }

        // Determine webhook URL: per-survey override takes precedence.
        $surveyUrl = trim((string) $this->get('webhook_url', 'Survey', $surveyId, ''));
        $globalUrl = trim((string) $this->get('webhook_url', null, null, ''));
        $url = $surveyUrl !== '' ? $surveyUrl : $globalUrl;

        if ($url === '') {
            $this->logWithLevel('No webhook URL configured – skipping.', CLogger::LEVEL_WARNING);
            return;
        }

        // Validate URL to prevent SSRF against internal/loopback targets.
        if (!$this->isSafeUrl($url)) {
            $this->logWithLevel(
                'Webhook URL rejected (unsafe/invalid).',
                CLogger::LEVEL_ERROR
            );
            return;
        }

        // Get HTTP method: per-survey override takes precedence over global.
        $surveyHttpMethod = trim((string) $this->get('http_method', 'Survey', $surveyId, ''));
        $globalHttpMethod = trim((string) $this->get('http_method', null, null, 'POST'));
        $httpMethod = strtoupper($surveyHttpMethod !== '' ? $surveyHttpMethod : $globalHttpMethod);

        // Get API key: per-survey override takes precedence over global.
        $surveySecretKey = trim((string) $this->get('secret_key', 'Survey', $surveyId, ''));
        $globalSecretKey = trim((string) $this->get('secret_key', null, null, ''));
        $secretKey = $surveySecretKey !== '' ? $surveySecretKey : $globalSecretKey;

        // Get include_responses: per-survey override takes precedence over global.
        $surveyIncludeResponses = trim((string) $this->get('include_responses', 'Survey', $surveyId, ''));
        $globalIncludeResponses = trim((string) $this->get('include_responses', null, null, '0'));
        $includeResponses = ($surveyIncludeResponses !== '' ? $surveyIncludeResponses : $globalIncludeResponses) === '1';

        // Get include_assessment_score: per-survey override takes precedence over global.
        $surveyAssessmentScore = trim((string) $this->get('include_assessment_score', 'Survey', $surveyId, ''));
        $globalAssessmentScore = trim((string) $this->get('include_assessment_score', null, null, '0'));
        $includeAssessmentScore = ($surveyAssessmentScore !== '' ? $surveyAssessmentScore : $globalAssessmentScore) === '1';

        // Get timeout: per-survey override takes precedence over global.
        $surveyTimeout = trim((string) $this->get('timeout_seconds', 'Survey', $surveyId, ''));
        $globalTimeout = (int) $this->get('timeout_seconds', null, null, 10);
        $timeout = max(1, $surveyTimeout !== '' ? (int) $surveyTimeout : $globalTimeout);

        $payload = $this->buildPayload($surveyId, $responseId, $includeResponses, $includeAssessmentScore);
        if ($payload === null) {
            return;
        }
        $this->dispatchWebhook($url, $httpMethod, $payload, $secretKey, $timeout);
    }

    /**
     * Render per-survey settings in the Survey Settings panel.
     *
     * @return void
     */
    public function beforeSurveySettings(): void
    {
        $event = $this->event;
        $surveyId = (int) $event->get('survey');

        $event->set(
            "surveysettings.{$this->id}",
            [
                'name' => get_class($this),
                'settings' => [
                    'enabled' => [
                        'type' => 'boolean',
                        'label' => $this->t('Enable webhook for this survey'),
                        'help' => $this->t('When disabled, no webhook is fired for this survey even if a global URL is set.'),
                        'current' => $this->get('enabled', 'Survey', $surveyId, false),
                    ],
                    'webhook_url' => [
                        'type' => 'string',
                        'label' => $this->t('Webhook URL (overrides global)'),
                        'help' => $this->t('Leave empty to use the global webhook URL.'),
                        'current' => $this->get('webhook_url', 'Survey', $surveyId, ''),
                    ],
                    'http_method' => [
                        'type' => 'select',
                        'label' => $this->t('HTTP Method (overrides global)'),
                        'options' => [
                            '' => $this->t('Use global setting'),
                            'POST' => 'POST',
                            'GET' => 'GET',
                        ],
                        'help' => $this->t('Override the global HTTP method for this survey.'),
                        'current' => $this->get('http_method', 'Survey', $surveyId, ''),
                    ],
                    'secret_key' => [
                        'type' => 'password',
                        'label' => $this->t('API Key (overrides global)'),
                        'help' => $this->t('Leave empty to use the global API key. If set, each request includes header x-limesurvey-header-auth with this value.'),
                        'current' => $this->get('secret_key', 'Survey', $surveyId, ''),
                    ],
                    'include_responses' => [
                        'type' => 'select',
                        'label' => $this->t('Include response data (overrides global)'),
                        'options' => [
                            '' => $this->t('Use global setting'),
                            '1' => $this->t('Enabled'),
                            '0' => $this->t('Disabled'),
                        ],
                        'help' => $this->t('When enabled, the full response answers are included in the webhook payload.'),
                        'current' => $this->get('include_responses', 'Survey', $surveyId, ''),
                    ],
                    'include_assessment_score' => [
                        'type' => 'select',
                        'label' => $this->t('Include assessment score (overrides global)'),
                        'options' => [
                            '' => $this->t('Use global setting'),
                            '1' => $this->t('Enabled'),
                            '0' => $this->t('Disabled'),
                        ],
                        'help' => $this->t('When enabled, the assessment score is included in the webhook payload.'),
                        'current' => $this->get('include_assessment_score', 'Survey', $surveyId, ''),
                    ],
                    'timeout_seconds' => [
                        'type' => 'int',
                        'label' => $this->t('Request timeout in seconds (overrides global)'),
                        'help' => $this->t('Leave empty to use the global timeout. Maximum number of seconds to wait for the webhook endpoint to respond.'),
                        'current' => $this->get('timeout_seconds', 'Survey', $surveyId, ''),
                    ],
                ],
            ]
        );
    }

    /**
     * Persist per-survey settings when the Survey Settings form is saved.
     *
     * @return void
     */
    public function newSurveySettings(): void
    {
        $event = $this->event;
        $surveyId = (int) $event->get('survey');

        foreach ($event->get('settings') as $name => $value) {
            $this->set($name, $value, 'Survey', $surveyId);
        }
    }

    // -------------------------------------------------------------------------
    // Internal helpers
    // -------------------------------------------------------------------------

    /**
     * Log a message only when it is enabled by the configured log level.
     *
     * @param string $message Log message
     * @param string $level   One of CLogger level constants
     *
     * @return void
     */
    private function logWithLevel(string $message, string $level): void
    {
        if (!$this->shouldLogAtLevel($level)) {
            return;
        }

        $this->log($message, $level);
    }

    /**
     * Check if a message level should be logged for current configuration.
     *
     * @param string $messageLevel Message level
     *
     * @return bool
     */
    private function shouldLogAtLevel(string $messageLevel): bool
    {
        $levelPriority = [
            'ERROR' => 1,
            'WARNING' => 2,
            'TRACE' => 3,
        ];

        $configuredLevel = $this->getConfiguredLogLevel();
        $normalizedMessageLevel = strtoupper($messageLevel);
        $configuredPriority = $levelPriority[$configuredLevel] ?? $levelPriority['WARNING'];
        $messagePriority = $levelPriority[$normalizedMessageLevel] ?? $levelPriority['WARNING'];

        return $messagePriority <= $configuredPriority;
    }

    /**
     * Read and normalize the configured global log level.
     *
     * @return string
     */
    private function getConfiguredLogLevel(): string
    {
        $rawLevel = strtoupper(trim((string) $this->get('log_level', null, null, 'WARNING')));
        if (in_array($rawLevel, ['ERROR', 'WARNING', 'TRACE'], true)) {
            return $rawLevel;
        }

        return 'WARNING';
    }

    /** Read one saved row. Its native field names also index the version-specific field map. */
    private function buildPayload(
        int $surveyId,
        int $responseId,
        bool $includeResponses,
        bool $includeAssessmentScore
    ): ?array {
        try {
            $survey = Survey::model()->findByPk($surveyId);
            $row = $this->api->getResponse($surveyId, $responseId, false);
            if ($survey === null || $row === null) {
                $this->logWithLevel("Missing survey or response {$surveyId}/{$responseId}.", CLogger::LEVEL_WARNING);
                return null;
            }

            $attributes = $row->attributes;
            // The raw value 'I' delegates to the survey group. Use the effective options.
            $anonymous = method_exists($survey, 'getIsAnonymized')
                ? $survey->getIsAnonymized()
                : $survey->anonymized !== 'N';
            $payload = [
                'event' => 'afterSurveyComplete',
                'survey_id' => $surveyId,
                'response_id' => $responseId,
                'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
                'participant_email' => $anonymous
                    ? null
                    : $this->fetchParticipantEmail($surveyId, trim((string) ($attributes['token'] ?? ''))),
            ];

            $score = $includeAssessmentScore && (method_exists($survey, 'getIsAssessments')
                ? $survey->getIsAssessments()
                : $survey->assessments === 'Y');
            if (!$includeResponses && !$score) {
                return $payload;
            }

            $language = ($attributes['startlanguage'] ?? '') ?: $survey->language;
            $fields = createFieldMap($survey, 'full', false, false, $language);
            if (!$fields) {
                $this->logWithLevel("Missing field map for survey {$surveyId}.", CLogger::LEVEL_ERROR);
                return null;
            }

            if ($includeResponses) {
                if ($anonymous) {
                    unset($attributes['token']);
                }
                $payload['responses'] = $this->mapResponses($attributes, $fields);
            }
            if ($score) {
                try {
                    $payload['assessment_score'] = $this->assessmentTotal($attributes, $fields);
                } catch (Throwable $e) {
                    // A missing optional score must not suppress the completion event.
                    $this->logWithLevel("Score unavailable for {$surveyId}/{$responseId}.", CLogger::LEVEL_WARNING);
                }
            }
            return $payload;
        } catch (Throwable $e) {
            // Exception messages can contain SQL, tokens or submitted answer values.
            $this->logWithLevel(
                "Cannot build payload for {$surveyId}/{$responseId}: " . get_class($e),
                CLogger::LEVEL_ERROR
            );
            return null;
        }
    }

    private function fetchParticipantEmail(int $surveyId, string $token): ?string
    {
        if ($token === '') {
            return null;
        }
        try {
            $participant = Token::model($surveyId)->findByAttributes(['token' => $token]);
            $email = trim((string) ($participant->email ?? ''));
            return $email !== '' ? $email : null;
        } catch (Throwable $e) {
            $this->logWithLevel("Participant lookup failed for survey {$surveyId}.", CLogger::LEVEL_WARNING);
            return null;
        }
    }

    /**
     * Keep the LimeSurvey 6 getResponse() contract: title[_aid], with an SGQA
     * fallback when a question code is empty or has already been used.
     */
    private function mapResponses(array $attributes, array $fields): array
    {
        $answers = [];
        $slots = [];
        foreach ($fields as $field) {
            if (($field['type'] ?? '') === 'R' && !empty($field['aid'])) {
                $slots[$field['qid']][] = $field['aid'];
            }
        }

        foreach ($attributes as $name => $value) {
            $field = $fields[$name] ?? [];
            if (empty($field['qid'])) {
                $answers[$name] = $value;
                continue;
            }

            // LS7 stores one ordered JSON list. LS6 delivered one key per position.
            if ($field['type'] === 'R' && $name === 'Q' . $field['qid']) {
                $items = $slots[$field['qid']] ?? [];
                $ranked = ($value === null || $value === '') ? [] : $value;
                if (is_string($ranked)) {
                    $ranked = json_decode($ranked, true, 512, JSON_THROW_ON_ERROR);
                }
                if (!$items && $ranked === []) {
                    continue;
                }
                if (!is_array($ranked) || !array_is_list($ranked) || count($ranked) > count($items)) {
                    throw new UnexpectedValueException('Invalid ranking or missing ranking positions');
                }
                foreach ($items as $index => $aid) {
                    $field['aid'] = $aid;
                    $answers[$this->responseKey($field, $name, $answers)] = $ranked[$index] ?? null;
                }
                continue;
            }
            $answers[$this->responseKey($field, $name, $answers)] = $value;
        }
        return $answers;
    }

    private function responseKey(array $field, string $name, array $answers): string
    {
        $title = (string) ($field['title'] ?? '');
        $aid = (string) ($field['aid'] ?? '');
        $code = $title . ($aid !== '' ? '_' . $aid : '');
        if (isset($field['title']) && !empty($code) && !array_key_exists($code, $answers)) {
            return $code;
        }
        if (!isset($field['sid'], $field['gid']) || !str_starts_with($name, 'Q')) {
            return $name;
        }

        $suffix = str_ends_with($name, '_Cfilecount') ? '_filecount' : $aid;
        if (preg_match('/#[01]$/', $name, $scale)) {
            $suffix .= $scale[0];
        }
        return $field['sid'] . 'X' . $field['gid'] . 'X' . $field['qid'] . $suffix;
    }

    /** Evaluate stored answers by native column, never by a potentially repeated question code. */
    private function assessmentTotal(array $attributes, array $fields): float
    {
        $total = 0.0;
        $weights = [];
        $scores = [];
        foreach ($fields as $field) {
            $qid = (int) ($field['qid'] ?? 0);
            $value = $attributes[$field['fieldname'] ?? ''] ?? null;
            $type = $field['type'] ?? '';
            if ($qid <= 0 || !is_scalar($value) || $value === '') {
                continue;
            }
            if ($type === 'M' || $type === 'P') {
                if ($value === 'Y') {
                    $weights[$qid] ??= (int) (QuestionAttribute::model()->getQuestionAttributes($qid)['assessment_value'] ?? 0);
                    $total += $weights[$qid];
                }
                continue;
            }
            if (!in_array($type, ['1', 'F', 'H', 'W', 'Z', 'L', '!', 'O'], true)) {
                continue;
            }
            $scale = (int) ($field['scale_id'] ?? 0);
            $scores[$qid][$scale][$value] ??= (float) (Answer::model()->findByAttributes([
                'qid' => $qid, 'code' => $value, 'scale_id' => $scale,
            ])->assessment_value ?? 0);
            $total += $scores[$qid][$scale][$value];
        }
        return $total;
    }

    /**
     * Dispatch the HTTP request to the webhook endpoint.
     *
     * @param string               $url        Target URL
     * @param string               $method     HTTP method ('POST' or 'GET')
     * @param array<string, mixed> $payload    Data to send
     * @param string               $secretKey  Optional API key for x-limesurvey-header-auth header
     * @param int                  $timeout    cURL timeout in seconds
     *
     * @return void
     */
    private function dispatchWebhook(
        string $url,
        string $method,
        array $payload,
        string $secretKey,
        int $timeout
    ): void {
        if (!function_exists('curl_init')) {
            $this->logWithLevel('cURL extension is not available.', CLogger::LEVEL_ERROR);
            return;
        }

        $jsonBody = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($jsonBody === false) {
            $this->logWithLevel('Failed to JSON-encode payload.', CLogger::LEVEL_ERROR);
            return;
        }

        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
            'X-LimeSurvey-Event: afterSurveyComplete',
        ];

        if ($secretKey !== '') {
            if (strpbrk($secretKey, "\r\n") !== false) {
                $this->logWithLevel('Invalid API key header.', CLogger::LEVEL_ERROR);
                return;
            }
            $headers[] = 'x-limesurvey-header-auth: ' . $secretKey;
        }

        $ch = curl_init();

        if ($method === 'GET') {
            $separator = (strpos($url, '?') === false) ? '?' : '&';
            $getUrl = $url . $separator . http_build_query($payload);
            curl_setopt($ch, CURLOPT_URL, $getUrl);
        } else {
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonBody);
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min($timeout, 5),
            // Security: enforce TLS certificate verification.
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            // Disallow redirects to prevent SSRF via open redirects.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
        ]);

        curl_exec($ch);
        $httpStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_errno($ch);
        curl_close($ch);

        if ($curlError !== 0) {
            $this->logWithLevel(
                "cURL error for survey {$payload['survey_id']}: {$curlError}",
                CLogger::LEVEL_ERROR
            );
            return;
        }

        if ($httpStatus < 200 || $httpStatus >= 300) {
            $this->logWithLevel(
                "Webhook returned HTTP {$httpStatus} for survey {$payload['survey_id']}.",
                CLogger::LEVEL_WARNING
            );
        } else {
            $this->logWithLevel(
                "Webhook delivered successfully (HTTP {$httpStatus}) for survey {$payload['survey_id']}.",
                CLogger::LEVEL_TRACE
            );
        }
    }

    /**
     * Validate that a URL is safe to call (HTTPS preferred, no internal/loopback hosts).
     *
     * Rules:
     * - Must be a syntactically valid URL.
     * - Scheme must be http or https.
     * - Reject common loopback and private address literals.
     *   (Checked by regex on the hostname string; a full DNS resolution check
     *    is intentionally omitted to avoid DNS-round-trip overhead in every
     *    request. Admins are responsible for not pointing the URL at internal hosts.)
     *
     * @param string $url URL to validate
     *
     * @return bool
     */
    private function isSafeUrl(string $url): bool
    {
        $parts = parse_url($url);

        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }

        if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return false;
        }

        $host = strtolower($parts['host']);

        // Block obvious loopback / internal hostnames.
        $blockedPatterns = [
            '/^localhost$/i',
            '/^127\.\d+\.\d+\.\d+$/',   // 127.x.x.x
            '/^10\.\d+\.\d+\.\d+$/',    // 10.x.x.x
            '/^172\.(1[6-9]|2\d|3[01])\.\d+\.\d+$/', // 172.16-31.x.x
            '/^192\.168\.\d+\.\d+$/',   // 192.168.x.x
            '/^169\.254\.\d+\.\d+$/',   // 169.254.x.x link-local
            '/^::1$/',                  // IPv6 loopback
            '/^0\.0\.0\.0$/',
        ];

        foreach ($blockedPatterns as $pattern) {
            if (preg_match($pattern, $host)) {
                return false;
            }
        }

        return true;
    }
}
