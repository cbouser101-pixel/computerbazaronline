<?php
declare(strict_types=1);

namespace LeadOps\Domain\Call;

final class CallClassifier
{
    /** @var list<string> */
    public const ACTIVE_STATUSES = [
        'queued', 'ringing', 'in-progress', 'in_progress', 'ongoing', 'live',
        'started', 'initiated', 'connecting', 'connected', 'answered', 'dialing', 'calling', 'active', 'pending',
    ];

    /** @var list<string> */
    public const TERMINAL_SUCCESS_STATUSES = [
        'completed', 'ended', 'user-ended', 'agent-ended', 'success',
    ];

    /** @var list<string> */
    public const TERMINAL_FAILURE_STATUSES = [
        'failed', 'no-answer', 'not_answered', 'busy', 'missed', 'cancelled', 'canceled', 'error',
    ];

    public static function isActiveStatus(string $status): bool
    {
        return in_array(strtolower(trim($status)), self::ACTIVE_STATUSES, true);
    }

    public static function isTerminalStatus(string $status): bool
    {
        $st = strtolower(trim($status));
        return in_array($st, self::TERMINAL_SUCCESS_STATUSES, true) || in_array($st, self::TERMINAL_FAILURE_STATUSES, true);
    }

    /**
     * @param array<string, mixed> $call
     */
    public static function classify(array $call): string
    {
        $status = strtolower((string) ($call['status'] ?? ($call['call_status'] ?? '')));
        $endReason = strtolower((string) ($call['endReason'] ?? ($call['errorMessage'] ?? '')));
        $duration = (int) ($call['durationSeconds'] ?? ($call['duration'] ?? 0));
        $structured = isset($call['structuredOutput']) && is_array($call['structuredOutput']) ? $call['structuredOutput'] : [];

        if (in_array($status, ['no-answer', 'busy', 'canceled', 'cancelled', 'failed', 'not_answered', 'missed'], true)) {
            if (
                str_contains($endReason, 'invalid_number')
                || str_contains($endReason, 'invalid destination')
                || str_contains($endReason, '403')
                || str_contains($endReason, 'forbidden')
            ) {
                return 'Wrong Number';
            }
            if ($status === 'failed' && $duration === 0 && $endReason !== '') {
                return 'Call Failed';
            }
            return 'Not Received';
        }

        $hasPositiveStructured = false;
        foreach (['candidateInterest', 'interest', 'qualification', 'outcome', 'result'] as $key) {
            if (!isset($structured[$key])) {
                continue;
            }
            $value = is_bool($structured[$key])
                ? ($structured[$key] ? 'interested' : 'not interested')
                : strtolower((string) $structured[$key]);
            if (preg_match('/not[\s_-]*interested|declined|rejected|not[\s_-]*looking|do[\s_-]*not[\s_-]*contact|opted[\s_-]*out/i', $value)) {
                return 'Not Interested';
            }
            if (preg_match('/wrong[\s_-]*number|invalid[\s_-]*number/i', $value)) {
                return 'Wrong Number';
            }
            if (preg_match('/\b(interested|qualified|accepted|interview)\b/i', $value)
                && !preg_match('/not[\s_-]*interested|unqualified/i', $value)
            ) {
                $hasPositiveStructured = true;
            }
        }

        $turns = self::extractTranscriptTurns($call);
        $userParts = [];
        $allParts = [];
        $hasAssistantTurns = false;
        foreach ($turns as $turn) {
            $allParts[] = $turn['text'];
            if ($turn['role'] === 'user') {
                $userParts[] = $turn['text'];
            } elseif ($turn['role'] === 'assistant') {
                $hasAssistantTurns = true;
            }
        }
        $candidateText = strtolower(implode(' ', $userParts));
        $fullText = strtolower(implode(' ', $allParts));
        if ($candidateText === '' && !$hasAssistantTurns && $fullText !== '') {
            $candidateText = $fullText;
        }

        if (in_array($status, ['completed', 'ended', 'user-ended', 'agent-ended', 'success'], true)) {
            if ($duration === 0) {
                return 'Call Failed';
            }
            if ($fullText !== '' && (
                preg_match('/\b(voicemail|forwarded to voicemail|at the tone,?\s*please record)\b|वॉयस\s*मेल/iu', $fullText)
                || (count($userParts) <= 2 && preg_match('/\b(person you are trying to reach is not available|switched off|out of coverage)\b|उपलब्ध नहीं|स्विच\s*ऑफ|आउट ऑफ कवरेज/iu', $fullText))
            )) {
                return 'Not Received';
            }
            if (!$hasPositiveStructured && $userParts === [] && ($duration <= 15 || $endReason === 'max_idle_timeout' || ($fullText === '' && empty($call['recordingUrl']) && empty($call['recording_url'])))) {
                return 'Not Received';
            }
        }

        if ($candidateText !== '') {
            if (preg_match('/\b(wrong number|wrong person|galat number|galat call)\b|गलत\s*नंबर|रॉन्ग\s*नंबर|गलत\s*कॉल/iu', $candidateText)) {
                return 'Wrong Number';
            }
            if (preg_match('/\b(not interested|no thanks|do not contact|don\'t contact|not looking for (?:a )?(?:job|work)|already (?:working|accepted)|interest(?:ed)? nahi|nahi chahiye|job nahi karn[ai])\b/iu', $candidateText)
                || preg_match('/(नहीं चाहिए|इंटरेस्टेड नहीं|इंटरेस्ट ही नहीं|कोई इंटरेस्ट नहीं|जरूरत नहीं|कॉल मत|फोन मत|परेशान मत|मत करो|मत कीजिए|जॉब नहीं करना|जॉब नहीं करनी|जॉब लग गई|अभी.*ऑफिस का काम कर रहा)/u', $candidateText)
            ) {
                return 'Not Interested';
            }
            if (preg_match('/\b(i am interested|i\'m interested|interested in (?:the|this|your) (?:job|role|position|laptop|product|order)|schedule (?:an )?interview|available for interview|please send (?:the )?(?:details|link|price|catalogue|location))\b/iu', $candidateText)
                || preg_match('/\b(?:han|haan|hanji|ji|yes|ok|okay|theek)\b.{0,40}\b(?:interested|aa\s*jaunga|aa\s*jaaunga|aaunga|aunga|aa\s*sakta|kar\s*lunga|karunga|dunga|de\s*dunga|interview|join|lena\s*hai|chahiye|bhej\s*do|kar\s*do|dekhna\s*hai|visit)\b/iu', $candidateText)
                || preg_match('/\b(?:interview\s+(?:de(?:na|ne|ga|nga)|ke\s+liye|kab|kahan|kaha|aana|aa\s*jaunga|aaunga)|kal\s+(?:aa\s*jaunga|aaunga|aa\s*sakta|milte)|aaj\s+(?:aa\s*jaunga|aaunga)|location\s+bhej|address\s+bhej|link\s+bhej|details\s+bhej|price\s+batao|laptop\s+(?:chahiye|lena|kharid)|payment\s+link|whatsapp\s+(?:pe|par)\s+bhej|job\s+(?:chahiye|karna|karni)|interested\s+(?:hu|hoon|hun))\b/iu', $candidateText)
                || preg_match('/(हाँ.*इंटरेस्टेड|इंटरव्यू.*(?:आ|दूँ|आऊँ|देना|दूँगा|दूंगा|कब|कहाँ|लोकेशन)|मैं तैयार|इंटरेस्टेड हूँ|इंटरेस्टेड हूं|मेरे को जॉब|मुझे जॉब|जॉब के लिए अप्लाई|जॉब चाहिए|नौकरी\s*(?:चाहिए|करनी|करना)|अभी आ रहा|ऑफिस\s*(?:आ|कब|कहाँ)|आ जाऊंगा|आ जाऊँगा|आ सकता हूँ|कल.*आऊंगा|लैपटॉप\s*(?:चाहिए|लेना|खरीद|देखना)|लिंक\s*भेज|व्हाट्सएप\s*(?:पे|पर)\s*भेज|प्राइस\s*बताओ|रेट\s*बताओ|डिटेल्स\s*भेज)/u', $candidateText)
            ) {
                return 'Interview Interested';
            }
        }

        if (count($userParts) >= 2
            && (preg_match('/(इंटरव्यू अपॉइंटमेंट.*कंफर्म|इंटरव्यू रिक्वेस्ट नोट कर ली|interview request note कर ली)/iu', $fullText)
                || preg_match('/(interview appointment booked|appointment booked|slot booked|qualified)/i', $endReason))
        ) {
            return 'Interview Interested';
        }

        foreach (['candidateInterest', 'interest', 'qualification', 'outcome', 'result'] as $key) {
            if (!isset($structured[$key])) {
                continue;
            }
            $value = is_bool($structured[$key])
                ? ($structured[$key] ? 'interested' : 'not interested')
                : strtolower((string) $structured[$key]);
            if (preg_match('/\b(interested|qualified|accepted|interview)\b/i', $value)
                && !preg_match('/not[\s_-]*interested|unqualified/i', $value)
            ) {
                return 'Interview Interested';
            }
        }

        if (in_array($status, self::TERMINAL_SUCCESS_STATUSES, true) && $duration > 0) {
            return 'Call Received';
        }
        if (in_array($status, self::ACTIVE_STATUSES, true)) {
            return 'Pending Call';
        }
        return 'Call Failed';
    }

    /**
     * @param array<string, mixed> $call
     * @return list<array{role: string, label: string, text: string}>
     */
    private static function extractTranscriptTurns(array $call): array
    {
        foreach (['transcript', 'transcription', 'messages', 'turns'] as $arrField) {
            if (!empty($call[$arrField]) && is_array($call[$arrField])) {
                $turns = self::normalizeTurnArray($call[$arrField]);
                if ($turns !== []) {
                    return $turns;
                }
            }
        }
        $raw = self::transcriptText($call);
        return $raw !== '' ? self::parseTurnsFromRaw($raw) : [];
    }

    /**
     * @param array<string, mixed> $call
     */
    public static function transcriptText(array $call): string
    {
        foreach (['transcript', 'transcription', 'messages', 'turns', 'conversation'] as $arrField) {
            if (!empty($call[$arrField]) && is_array($call[$arrField])) {
                $turns = self::normalizeTurnArray($call[$arrField]);
                if ($turns !== []) {
                    return self::formatTurnsToText($turns);
                }
            }
        }
        foreach (['transcription_text', 'transcript_text', 'transcriptText', 'transcript', 'transcription', 'dialogue'] as $strField) {
            if (!empty($call[$strField]) && is_string($call[$strField])) {
                $raw = trim($call[$strField]);
                if ($raw === '') {
                    continue;
                }
                if ($raw[0] === '[' || $raw[0] === '{') {
                    $turns = self::parseTurnsFromRaw($raw);
                    if ($turns !== []) {
                        return self::formatTurnsToText($turns);
                    }
                }
                return $raw;
            }
        }
        return '';
    }

    /**
     * @param array<string, mixed> $call
     */
    private static function extractCandidateUtterances(array $call): string
    {
        foreach (['transcript', 'transcription', 'messages', 'turns'] as $arrField) {
            if (!empty($call[$arrField]) && is_array($call[$arrField])) {
                $parts = [];
                foreach (self::normalizeTurnArray($call[$arrField]) as $turn) {
                    if ($turn['role'] === 'user') {
                        $parts[] = $turn['text'];
                    }
                }
                if ($parts !== []) {
                    return strtolower(implode(' ', $parts));
                }
            }
        }

        $raw = self::transcriptText($call);
        if ($raw === '') {
            return '';
        }
        $parts = [];
        foreach (self::parseTurnsFromRaw($raw) as $turn) {
            if ($turn['role'] === 'user') {
                $parts[] = $turn['text'];
            }
        }
        return strtolower(implode(' ', $parts));
    }

    /**
     * @param array<string, mixed> $call
     */
    public static function extractRecordingUrl(array $call): string
    {
        $candidates = [
            $call['recordingUrl'] ?? null,
            $call['recording_url'] ?? null,
            $call['audioUrl'] ?? null,
            $call['audio_url'] ?? null,
            $call['mediaUrl'] ?? null,
            isset($call['recording']) && is_array($call['recording'])
                ? ($call['recording']['downloadUrl'] ?? ($call['recording']['url'] ?? ($call['recording']['mp3Url'] ?? null)))
                : null,
            isset($call['artifact']) && is_array($call['artifact'])
                ? ($call['artifact']['recordingUrl'] ?? ($call['artifact']['stereoRecordingUrl'] ?? null))
                : null,
        ];
        foreach ($candidates as $url) {
            if (is_string($url) && trim($url) !== '') {
                return trim($url);
            }
        }
        return '';
    }

    /**
     * Parse raw DB/API transcript (JSON turns or plain text) into clean dialog turns.
     *
     * @return list<array{role: string, label: string, text: string}>
     */
    public static function parseTurnsFromRaw(?string $raw): array
    {
        $trimmed = trim(str_replace("\r", '', (string) $raw));
        if ($trimmed === '') {
            return [];
        }

        if ($trimmed[0] === '[' || $trimmed[0] === '{') {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                $items = $decoded;
                foreach (['transcript', 'transcription', 'messages', 'turns', 'conversation', 'dialogue'] as $wrapper) {
                    if (isset($decoded[$wrapper]) && is_array($decoded[$wrapper])) {
                        $items = $decoded[$wrapper];
                        break;
                    }
                }
                if (isset($items[0]) || $items === []) {
                    $turns = self::normalizeTurnArray($items);
                    if ($turns !== []) {
                        return $turns;
                    }
                }
            }
        }

        $turns = [];
        $lines = preg_split('/\n+/', $trimmed) ?: [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^(assistant|ai voice agent|ai agent|agent|ai|bot|model|system|user|candidate|caller|customer|human)\s*:\s*(.*)$/iu', $line, $m)) {
                $role = self::normalizeSpeakerRole($m[1]);
                $text = trim($m[2]);
                if ($text !== '') {
                    $turns[] = [
                        'role' => $role,
                        'label' => self::speakerLabelForRole($role),
                        'text' => $text,
                    ];
                }
            } elseif ($turns !== []) {
                $last = count($turns) - 1;
                $turns[$last]['text'] .= "\n" . $line;
            } else {
                $turns[] = [
                    'role' => 'system',
                    'label' => 'Transcript',
                    'text' => $line,
                ];
            }
        }
        return $turns;
    }

    /**
     * @param array<mixed> $items
     * @return list<array{role: string, label: string, text: string}>
     */
    public static function normalizeTurnArray(array $items): array
    {
        $turns = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                if (is_string($item) && trim($item) !== '') {
                    $turns[] = ['role' => 'system', 'label' => 'Transcript', 'text' => trim($item)];
                }
                continue;
            }
            $rawRole = (string) ($item['role'] ?? ($item['speaker'] ?? ($item['sender'] ?? ($item['participant'] ?? ($item['from'] ?? ($item['type'] ?? ''))))));
            $role = self::normalizeSpeakerRole($rawRole);
            $rawText = $item['text'] ?? ($item['message'] ?? ($item['content'] ?? ($item['utterance'] ?? ($item['transcript'] ?? ''))));
            if (is_array($rawText)) {
                $rawText = implode(' ', array_map(static fn ($x): string => is_scalar($x) ? (string) $x : '', $rawText));
            }
            $text = trim((string) $rawText);
            if ($text === '') {
                continue;
            }
            $turns[] = [
                'role' => $role,
                'label' => self::speakerLabelForRole($role),
                'text' => $text,
            ];
        }
        return $turns;
    }

    private static function normalizeSpeakerRole(string $rawRole): string
    {
        $r = strtolower(trim($rawRole));
        if (in_array($r, ['assistant', 'ai voice agent', 'ai agent', 'agent', 'ai', 'bot', 'model'], true)) {
            return 'assistant';
        }
        if (in_array($r, ['user', 'candidate', 'caller', 'customer', 'human'], true)) {
            return 'user';
        }
        return 'system';
    }

    private static function speakerLabelForRole(string $role): string
    {
        return match ($role) {
            'assistant' => 'AI Voice Agent',
            'user' => 'Candidate',
            default => 'Transcript',
        };
    }

    /**
     * @param list<array{role: string, label: string, text: string}> $turns
     */
    private static function formatTurnsToText(array $turns): string
    {
        $lines = [];
        foreach ($turns as $turn) {
            $prefix = match ($turn['role']) {
                'assistant' => 'Assistant',
                'user' => 'User',
                default => 'Transcript',
            };
            $lines[] = $prefix . ': ' . $turn['text'];
        }
        return implode("\n", $lines);
    }

    public static function validContactName($value): string
    {
        if (!is_string($value) && !is_numeric($value)) {
            return '';
        }
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) $value));
        if ($name === '' || mb_strlen($name, 'UTF-8') > 120 || preg_match('/^[+0-9() .-]+$/', $name)) {
            return '';
        }
        $lower = strtolower($name);
        $placeholders = [
            'unknown', 'none', 'null', 'anonymous', 'caller', 'customer',
            'candidate', 'user', 'contact', 'lead', 'customer name',
            'name not returned by vozon', 'name unavailable', 'not returned',
        ];
        if (in_array($lower, $placeholders, true)
            || preg_match('/^(?:caller|customer|candidate|contact|lead)[\s#-]*\d+$/i', $name)) {
            return '';
        }
        return $name;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function findContactName(array $payload, int $depth = 0): string
    {
        if ($depth > 5) {
            return '';
        }
        $first = (string) ($payload['firstName'] ?? ($payload['first_name'] ?? ($payload['givenName'] ?? '')));
        $last = (string) ($payload['lastName'] ?? ($payload['last_name'] ?? ($payload['familyName'] ?? '')));
        if (trim($first . $last) !== '') {
            $combined = self::validContactName(trim($first . ' ' . $last));
            if ($combined !== '') {
                return $combined;
            }
        }
        $nameKeys = [
            'caller_name', 'callerName', 'calleeName', 'participantName', 'recipientName',
            'userName', 'displayName', 'candidate_name', 'candidateName', 'customer_name',
            'customerName', 'contact_name', 'contactName', 'full_name', 'fullName', 'lead_name', 'leadName',
        ];
        if ($depth > 0) {
            $nameKeys[] = 'name';
        }
        foreach ($nameKeys as $key) {
            if (!isset($payload[$key])) {
                continue;
            }
            if (is_array($payload[$key])) {
                $nested = self::findContactName($payload[$key], $depth + 1);
                if ($nested !== '') {
                    return $nested;
                }
            } else {
                $valid = self::validContactName($payload[$key]);
                if ($valid !== '') {
                    return $valid;
                }
            }
        }
        foreach (['metadata', 'structuredOutput', 'contact', 'customer', 'candidate', 'lead', 'variables', 'data', 'result', 'output', 'input'] as $sub) {
            if (isset($payload[$sub]) && is_array($payload[$sub])) {
                $nested = self::findContactName($payload[$sub], $depth + 1);
                if ($nested !== '') {
                    return $nested;
                }
            }
        }
        return '';
    }

    public static function transcriptContactName(string $transcript): string
    {
        if (trim($transcript) === '') {
            return '';
        }
        $turns = self::parseTurnsFromRaw($transcript);
        $hasCandidate = false;
        $previousWasNameQuestion = false;
        foreach ($turns as $turn) {
            if ($turn['role'] === 'assistant') {
                $previousWasNameQuestion = (bool) preg_match('/\b(?:your name|who am i speaking (?:to|with)|may i know your name)\b|(?:आपका नाम|तुम्हारा नाम|नाम क्या)/iu', $turn['text']);
                continue;
            }
            if ($turn['role'] !== 'user') {
                continue;
            }
            $hasCandidate = true;
            $name = self::nameFromCandidateText($turn['text']);
            if ($name !== '') {
                return $name;
            }
            if ($previousWasNameQuestion) {
                $answer = trim((string) preg_replace('/^(?:yes|yeah|ji|jee|haan|hello|hi|it is|it\'s|i am|i\'m)\s*[,.:\-]?\s*/iu', '', trim($turn['text'])));
                if (preg_match('/^[\p{L}][\p{L} .\'-]{0,60}$/u', $answer)
                    && count(preg_split('/\s+/u', $answer) ?: []) <= 3
                    && !preg_match('/^(?:yes|no|okay|ok|thanks|thank you|hello|hi|ji|jee|haan|sir|madam|interested|available|हाँ|नहीं|जी|ठीक)$/iu', $answer)) {
                    $name = self::validContactName(trim($answer, " .'-"));
                    if ($name !== '') {
                        return $name;
                    }
                }
            }
            $previousWasNameQuestion = false;
        }
        if (!$hasCandidate && count($turns) === 1 && $turns[0]['role'] === 'system') {
            return self::nameFromCandidateText($turns[0]['text']);
        }
        return '';
    }

    private static function nameFromCandidateText(string $text): string
    {
        $patterns = [
            '/\b(?:my name is|name is|this is)\s+([\p{L}][\p{L} .\'-]{0,70})/iu',
            '/\b(?:mera naam|naam mera)\s+([\p{L}][\p{L} .\'-]{0,70})/iu',
            '/(?:मेरा नाम|नाम मेरा)\s+([\p{Devanagari}]+(?:\s+[\p{Devanagari}]+){0,3})/u',
            '/(?:मैं|मै)\s+([\p{Devanagari}]+(?:\s+[\p{Devanagari}]+){0,2})\s+बोल/u',
            '/\b([\p{L}]+(?:\s+[\p{L}]+){0,2})\s+(?:speaking|bol raha|bol rahi|here)\b/iu',
        ];
        foreach ($patterns as $pattern) {
            if (!preg_match($pattern, $text, $match)) {
                continue;
            }
            $name = trim((string) (preg_split('/[,;.!?\n]|\s+(?:\b(?:and|but|i|am|from|speaking|here|hai|hu|hun|hoon|interested|available|looking|calling|for|the|a|an)\b|है|हूँ|हूं|बोल|जी)/iu', $match[1], 2)[0] ?? ''));
            $name = implode(' ', array_slice(preg_split('/\s+/u', $name) ?: [], 0, 4));
            if (preg_match('/^(?:yes|no|okay|ok|thanks|thank|hello|hi|ji|jee|haan|sir|madam|customer|candidate|interested|available|fine|good|ready|calling|looking|job|work|scam|not|unknown|a|an|the|my|your|our|this|that)(?:\s|$)/iu', $name)) {
                continue;
            }
            $valid = self::validContactName($name);
            if ($valid !== '') {
                return $valid;
            }
        }
        return '';
    }
}
