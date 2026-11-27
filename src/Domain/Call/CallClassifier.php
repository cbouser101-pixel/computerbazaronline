<?php
declare(strict_types=1);

namespace LeadOps\Domain\Call;

final class CallClassifier
{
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

        foreach (['candidateInterest', 'interest', 'qualification', 'outcome', 'result'] as $key) {
            if (!isset($structured[$key])) {
                continue;
            }
            $value = is_bool($structured[$key])
                ? ($structured[$key] ? 'interested' : 'not interested')
                : strtolower((string) $structured[$key]);
            if (preg_match('/not interested|declined|rejected|not looking|do not contact/i', $value)) {
                return 'Not Interested';
            }
            if (preg_match('/interested|qualified|accepted|interview/i', $value) && !preg_match('/not interested|unqualified/i', $value)) {
                return 'Interview Interested';
            }
        }

        $candidateText = self::extractCandidateUtterances($call);
        if ($candidateText !== '') {
            if (preg_match('/\b(not interested|no thanks|do not contact|don\'t contact|not looking for (?:a )?(?:job|work)|already (?:working|accepted))\b/iu', $candidateText)
                || preg_match('/(नहीं चाहिए|इंटरेस्टेड नहीं|जरूरत नहीं|कॉल मत|मत करो)/u', $candidateText)
            ) {
                return 'Not Interested';
            }
            if (preg_match('/\b(i am interested|i\'m interested|interested in (?:the|this|your) (?:job|role|position)|schedule (?:an )?interview|available for interview|please send (?:the )?details)\b/iu', $candidateText)
                || preg_match('/(हाँ.*इंटरेस्टेड|इंटरव्यू.*आ|मैं तैयार|इंटरेस्टेड हूँ|इंटरेस्टेड हूं)/u', $candidateText)
            ) {
                return 'Interview Interested';
            }
        }

        if (in_array($status, ['completed', 'ended', 'user-ended', 'agent-ended', 'success'], true) && $duration > 0) {
            return 'Call Received';
        }
        if (in_array($status, ['queued', 'ringing', 'in-progress', 'ongoing', 'live'], true)) {
            return 'Call Received';
        }
        return 'Call Failed';
    }

    /**
     * @param array<string, mixed> $call
     */
    public static function transcriptText(array $call): string
    {
        foreach (['transcription_text', 'transcript_text'] as $field) {
            if (!empty($call[$field]) && is_string($call[$field])) {
                return trim($call[$field]);
            }
        }
        if (!empty($call['transcript']) && is_array($call['transcript'])) {
            $lines = [];
            foreach ($call['transcript'] as $turn) {
                if (!is_array($turn)) {
                    continue;
                }
                $role = isset($turn['role']) ? ucfirst((string) $turn['role']) : 'Speaker';
                $text = (string) ($turn['text'] ?? ($turn['message'] ?? ($turn['content'] ?? '')));
                if (trim($text) !== '') {
                    $lines[] = $role . ': ' . trim($text);
                }
            }
            return implode("\n", $lines);
        }
        if (!empty($call['transcript']) && is_string($call['transcript'])) {
            return trim($call['transcript']);
        }
        return '';
    }

    /**
     * @param array<string, mixed> $call
     */
    private static function extractCandidateUtterances(array $call): string
    {
        if (!empty($call['transcript']) && is_array($call['transcript'])) {
            $parts = [];
            foreach ($call['transcript'] as $turn) {
                if (!is_array($turn)) {
                    continue;
                }
                $role = strtolower((string) ($turn['role'] ?? ''));
                if (in_array($role, ['user', 'customer', 'caller', 'candidate'], true)) {
                    $parts[] = (string) ($turn['text'] ?? ($turn['message'] ?? ''));
                }
            }
            return strtolower(implode(' ', $parts));
        }

        $raw = self::transcriptText($call);
        if ($raw !== '' && preg_match_all('/(?:customer|candidate|user|caller)\s*:\s*([^\n]+)/iu', $raw, $matches)) {
            return strtolower(implode(' ', $matches[1]));
        }
        return '';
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
            'candidate', 'user', 'name not returned by vozon', 'name unavailable', 'not returned',
        ];
        if (in_array($lower, $placeholders, true) || str_starts_with($lower, 'caller ')) {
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
        if ($transcript === '') {
            return '';
        }
        if (preg_match('/\b(?:my name is|this is)\s+([\p{L}][\p{L} .\'-]{1,70})/iu', $transcript, $match)) {
            $parts = preg_split('/[,.!?\n]/u', trim($match[1]));
            return self::validContactName(trim((string) ($parts[0] ?? '')));
        }
        if (preg_match('/मेरा नाम\s+([\p{Devanagari}]+(?:\s+[\p{Devanagari}]+){0,2})/u', $transcript, $match)) {
            $name = (string) preg_replace('/\s+(है|हूँ|हूं)$/u', '', trim($match[1]));
            return self::validContactName($name);
        }
        return '';
    }
}
