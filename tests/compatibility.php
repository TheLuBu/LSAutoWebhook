<?php
// Run with php -n tests/compatibility.php 6|7 [path to application/libraries/PluginManager].
namespace LimeSurvey\PluginManager {
    if (PHP_SAPI !== 'cli' || extension_loaded('curl')) {
        exit("Run with PHP CLI -n, without the cURL extension.\n");
    }
    $branch = $argv[1] ?? '';
    if (!in_array($branch, ['6', '7'], true)) {
        exit("Expected 6 or 7.\n");
    }
    if (isset($argv[2])) {
        foreach (['iPlugin', 'PluginBase', 'LimesurveyApi'] as $name) {
            require $argv[2] . '/' . $name . '.php';
        }
    } else {
        class PluginBase {
            protected $event;
            protected $api;
            protected $id = 27;
        }
        class LimesurveyApi {
            public function getResponse($surveyId, $responseId, $map = true) {
                if ($map) {
                    throw new \LogicException('Expected raw attributes');
                }
                return \SurveyDynamic::model($surveyId)->findByPk($responseId);
            }
        }
    }
}

namespace {
    use LimeSurvey\PluginManager\LimesurveyApi;
    set_error_handler(static function ($level, $message) {
        throw new ErrorException($message, 0, $level);
    });
    require dirname(__DIR__) . '/AutoWebhook.php';

    function check($condition, $case) {
        if (!$condition) {
            throw new RuntimeException("Failed: $case");
        }
    }

    // Fake transport: no network or credentials needed, including on failure paths.
    foreach (['URL','POST','POSTFIELDS','RETURNTRANSFER','HTTPHEADER','TIMEOUT',
              'CONNECTTIMEOUT','SSL_VERIFYPEER','SSL_VERIFYHOST','FOLLOWLOCATION','MAXREDIRS'] as $key) {
        define("CURLOPT_$key", $key);
    }
    const CURLINFO_HTTP_CODE = 1;
    function curl_init() { return new stdClass(); }
    function curl_setopt($ch, $key, $value) { $ch->$key = $value; }
    function curl_setopt_array($ch, $options) { foreach ($options as $key => $value) { $ch->$key = $value; } }
    function curl_exec($ch) { $GLOBALS['requests'][] = $ch; return 'hidden-reply'; }
    function curl_getinfo($ch, $key) { return $GLOBALS['status']; }
    function curl_errno($ch) { return 0; }
    function curl_close($ch) {}
    class CLogger { const LEVEL_TRACE = 'trace', LEVEL_WARNING = 'warning', LEVEL_ERROR = 'error'; }

    class Survey {
        public $sid = 123456, $language = 'de', $anonymized = 'N', $assessments = 'Y';
        public $groupAssessments = 'N', $groupAnonymous = 'N';
        public function getIsAssessments() {
            return ($this->assessments === 'I' ? $this->groupAssessments : $this->assessments) === 'Y';
        }
        public function getIsAnonymized() {
            return ($this->anonymized === 'I' ? $this->groupAnonymous : $this->anonymized) === 'Y';
        }
        public static function model() { return $GLOBALS['survey']; }
        public function findByPk($id) { return $this; }
    }
    class SurveyDynamic {
        public static function model($id) { return new self(); }
        public function findByPk($id) { return $GLOBALS['row']; }
    }
    class Token {
        public static function model($id) { return new self(); }
        public function findByAttributes($query) {
            return $query['token'] === 'test-token' ? (object) ['email' => 'demo@example.invalid'] : null;
        }
    }
    class QuestionAttribute {
        public static function model() { return new self(); }
        public function getQuestionAttributes($id) { return ['assessment_value' => $id === 8 ? 1 : 3]; }
    }
    class Answer {
        public static function model() { return new self(); }
        public function findByAttributes($query) {
            $scores = [7 => ['A001' => 10], 1 => ['A' => 2], 4 => ['B' => -1, 'A' => 1]];
            $score = $scores[$query['qid']][$query['code']] ?? null;
            return $score === null ? null : (object) ['assessment_value' => $score];
        }
    }
    function createFieldMap($survey, $style, $refresh, $qid, $lang) { return $GLOBALS['fields']; }

    class TestWebhook extends AutoWebhook {
        public $settingsByScope = [], $logs = [], $subscriptions = [];
        public function __construct($manager = null, $id = 27) {
            $this->api = new LimesurveyApi();
            $this->id = 27;
            $this->event = new class {
                public $values = ['surveyId' => 123456, 'responseId' => 42];
                public function get($key) { return $this->values[$key] ?? null; }
            };
            $this->init();
        }
        public function responseId($id) { $this->event->values['responseId'] = $id; }
        public function gT($sToTranslate, $sEscapeMode = 'html', $sLanguage = null) { return $sToTranslate; }
        protected function subscribe($event, $function = null) { $this->subscriptions[] = $event; }
        protected function get($key = null, $model = null, $id = null, $default = null) {
            return $this->settingsByScope[$id ?? 0][$key] ?? $default;
        }
        public function log($message, $level = 'trace') { $this->logs[] = $message; }
    }

    $fields = $requests = [];
    $status = 200;
    $survey = new Survey();
    $row = (object) ['attributes' => ['id' => 42, 'startlanguage' => 'de', 'token' => 'test-token']];
    function field($qid, $type, $title, $aid, $suffix, $value, $stored = true) {
        global $fields, $row, $branch;
        $name = $branch === '6' ? "123456X12X$qid$aid" : "Q$qid$suffix";
        if ($type === '1' && $branch === '6') {
            $name .= substr($suffix, -2);
        }
        $fields[$name] = compact('qid', 'type', 'title', 'aid') + [
            'fieldname' => $name, 'sid' => 123456, 'gid' => 12,
        ];
        if ($stored) {
            $row->attributes[$name] = $value;
        }
    }
    field(1, 'L', 'CHOICE', '', '', 'A');
    field(2, 'M', 'MULTI', 'RED', '_S21', 'Y');
    field(2, 'M', 'MULTI', 'BLUE', '_S22', null);
    field(3, 'S', 'CHOICE', '', '', 'duplicate');
    field(4, 'F', 'GRID', 'ONE', '_S41', 'B');
    field(4, 'F', 'GRID', 'TWO', '_S42', 'A');
    if ($branch === '7') {
        field(5, 'R', 'RANK', '', '', '["b","a"]');
    }
    foreach (['b','a',null] as $idx => $item) {
        field(5, 'R', 'RANK', $idx+1, '_S' . ($idx+51), $item, $branch === '6');
    }

    $expected = ['id'=>42, 'startlanguage'=>'de', 'token'=>'test-token', 'CHOICE'=>'A',
        'MULTI_RED'=>'Y', 'MULTI_BLUE'=>null, '123456X12X3'=>'duplicate', 'GRID_ONE'=>'B',
        'GRID_TWO'=>'A', 'RANK_1'=>'b', 'RANK_2'=>'a', 'RANK_3'=>null];
    if ($branch === '6' && isset($argv[2])) {
        check((new LimesurveyApi())->getResponse(123456, 42) === $expected, 'native LS6 reference payload');
    }

    $plugin = new TestWebhook();
    check(in_array('afterSurveyComplete', $plugin->subscriptions, true), 'subscription');
    $plugin->settingsByScope[0] = ['webhook_url'=>'https://example.invalid/hidden-path',
        'secret_key'=>'hidden-key', 'include_responses'=>'1', 'include_assessment_score'=>'1',
        'log_level'=>'TRACE'];
    $plugin->afterSurveyComplete();
    check(count($requests) === 1, 'single delivery');
    $post = array_pop($requests);
    $payload = json_decode($post->POSTFIELDS, true, 512, JSON_THROW_ON_ERROR);
    check(isset($payload['timestamp']), 'timestamp');
    unset($payload['timestamp']);
    check($payload === ['event'=>'afterSurveyComplete', 'survey_id'=>123456, 'response_id'=>42,
        'participant_email'=>'demo@example.invalid', 'responses'=>$expected, 'assessment_score'=>5],
        'n8n payload and score');
    check(in_array('x-limesurvey-header-auth: hidden-key', $post->HTTPHEADER, true), 'header');
    check($post->SSL_VERIFYHOST === 2 && $post->SSL_VERIFYPEER && !$post->FOLLOWLOCATION, 'HTTP settings');

    $survey->assessments = $survey->anonymized = 'I';
    $survey->groupAssessments = $survey->groupAnonymous = 'Y';
    $plugin->afterSurveyComplete();
    $inherited = json_decode(array_pop($requests)->POSTFIELDS, true);
    check(($inherited['assessment_score'] ?? null) === 5, 'inherited assessment on');
    check($inherited['participant_email'] === null && !array_key_exists('token', $inherited['responses']),
        'inherited anonymity');
    $survey->groupAssessments = $survey->groupAnonymous = 'N';
    $plugin->afterSurveyComplete();
    $inherited = json_decode(array_pop($requests)->POSTFIELDS, true);
    check(!array_key_exists('assessment_score', $inherited)
        && $inherited['participant_email'] === 'demo@example.invalid', 'inherited settings off');
    $survey->anonymized = 'N';

    // With no participant token the top-level email remains null.
    $row->attributes['token'] = '';
    $survey->assessments = 'N';
    $plugin->afterSurveyComplete();
    $noToken = json_decode(array_pop($requests)->POSTFIELDS, true);
    check($noToken['participant_email'] === null && !isset($noToken['assessment_score']), 'tokenless and no assessments');
    $row->attributes['token'] = 'test-token';
    $survey->assessments = 'Y';

    // Both scales have the same title and aid. LS6 falls back to the SGQA name for the second.
    field(6, '1', 'DUAL', 'X', '_S61#0', 'A');
    field(6, '1', 'DUAL', 'X', '_S61#1', 'B');
    $expected += ['DUAL_X'=>'A', '123456X12X6X#1'=>'B'];
    $plugin->afterSurveyComplete();
    check(json_decode(array_pop($requests)->POSTFIELDS, true)['responses'] === $expected, 'dual scale keys');
    if ($branch === '6' && isset($argv[2])) {
        check((new LimesurveyApi())->getResponse(123456, 42) === $expected, 'dual scale native reference');
    }

    $plugin->responseId(null);
    $plugin->afterSurveyComplete();
    $plugin->responseId(42);
    $plugin->settingsByScope[123456] = ['enabled'=>'0'];
    $plugin->afterSurveyComplete();
    check(!$requests, 'preview and disabled survey');

    $survey->anonymized = 'Y';
    $plugin->settingsByScope[123456] = ['enabled'=>'1', 'include_assessment_score'=>'0'];
    $plugin->afterSurveyComplete();
    $anon = json_decode(array_pop($requests)->POSTFIELDS, true);
    check($anon['participant_email'] === null && !isset($anon['responses']['token'])
        && !isset($anon['assessment_score']), 'anonymous response and score override');

    $status = 500;
    $plugin->settingsByScope[123456] += ['http_method'=>'GET', 'include_responses'=>'0',
        'webhook_url'=>'https://example.invalid/other', 'secret_key'=>'override-key'];
    $plugin->afterSurveyComplete();
    $get = array_pop($requests);
    check(str_starts_with($get->URL, 'https://example.invalid/other?event=afterSurveyComplete')
        && !str_contains($get->URL, 'responses') && in_array('x-limesurvey-header-auth: override-key', $get->HTTPHEADER),
        'GET overrides');
    if ($branch === '7') {
        $row->attributes['Q5'] = 'bad json';
        $plugin->settingsByScope[123456] = ['enabled'=>1];
        $plugin->afterSurveyComplete();
        check(!$requests, 'invalid ranking');
    }
    check(!preg_match('/hidden-|demo@|test-token|override-key/', implode("\n", $plugin->logs)), 'log privacy');
    // Synthetic response with two ranked choices and an empty multiple-choice field.
    $status = 200;
    $fields = [];
    $row->attributes = [];
    $survey->assessments = 'I';
    $survey->groupAssessments = 'Y';
    $plugin->settingsByScope[123456] = ['enabled'=>'1'];
    field(7, 'L', 'Q001', '', '', 'A001');
    field(9, 'S', 'Q002', '', '', 'Test mit Umlauten äöüß');
    field(8, 'M', 'Q003', 'SQ001', '_S81', '');
    field(8, 'M', 'Q003', 'SQ002', '_S82', 'Y');
    if ($branch === '7') {
        field(10, 'R', 'Q004', '', '', '["SQ002","SQ001"]');
    }
    field(10, 'R', 'Q004', 1, '_S101', 'SQ002', $branch === '6');
    field(10, 'R', 'Q004', 2, '_S102', 'SQ001', $branch === '6');
    $plugin->afterSurveyComplete();
    check(count($requests) === 1, 'one completed survey, one delivery');
    $test = json_decode(array_pop($requests)->POSTFIELDS, true, 512, JSON_THROW_ON_ERROR);
    check($test['responses'] === [
        'Q001'=>'A001', 'Q002'=>'Test mit Umlauten äöüß', 'Q003_SQ001'=>'',
        'Q003_SQ002'=>'Y', 'Q004_1'=>'SQ002', 'Q004_2'=>'SQ001',
    ], 'UTF-8, empty option and reversed ranking');
    check($test['assessment_score'] === 11, '10 points plus one selected option');
    echo "OK PHP " . PHP_VERSION . " / LimeSurvey $branch\n";
}
