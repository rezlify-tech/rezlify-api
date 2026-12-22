<?php

namespace App\Support;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** The extra questions an organiser adds to a form, and the answers people give. */
class EventQuestions
{
    public const TYPES = ['text', 'long', 'email', 'phone', 'number', 'date', 'choice', 'checkboxes', 'dropdown', 'rating', 'scale', 'time', 'agree'];

    /** Forms must never be used to collect people's secrets. */
    private const SECRETS = '/\b(passwords?|passcode|pin|otp|bvn|nin|cvv|card (number|details)|seed phrase|one[- ]time (code|password))\b/i';

    /**
     * @param  array<int, mixed>  $input
     * @return array<int, array{id: string, label: string, type: string, required: bool, options: array<int, string>}>
     */
    public static function clean(array $input): array
    {
        $questions = [];
        $seen = [];

        foreach (array_values($input) as $i => $row) {
            $label = trim((string) ($row['label'] ?? ''));
            $type = (string) ($row['type'] ?? 'text');

            if ($label === '' || mb_strlen($label) > 200 || ! in_array($type, self::TYPES, true)) {
                self::fail("questions.$i", 'Every question needs a label and a type.');
            }
            if (preg_match(self::SECRETS, $label)) {
                self::fail("questions.$i", 'For everyone’s safety, forms can’t ask for passwords, PINs, codes, BVN, NIN or card details.');
            }

            $options = [];
            if (in_array($type, ['choice', 'checkboxes', 'dropdown'], true)) {
                $options = array_values(array_unique(array_filter(
                    array_map(fn ($o) => Str::limit(trim((string) $o), 100, ''), (array) ($row['options'] ?? [])),
                    fn ($o) => $o !== '',
                )));
                if (count($options) < 1 || count($options) > 30) {
                    self::fail("questions.$i", 'Give between 1 and 30 options.');
                }
            }

            $id = preg_match('/^[a-z0-9]{8}$/', (string) ($row['id'] ?? '')) ? $row['id'] : Str::lower(Str::random(8));
            while (isset($seen[$id])) {
                $id = Str::lower(Str::random(8));
            }
            $seen[$id] = true;

            $questions[] = ['id' => $id, 'label' => $label, 'type' => $type, 'required' => $type === 'agree' || (bool) ($row['required'] ?? false), 'options' => $options];
        }

        return $questions;
    }

    /** Checks the answers against the questions and keeps only what was asked. */
    public static function answers(array $questions, array $given): array
    {
        $answers = [];

        foreach ($questions as $q) {
            $value = $given[$q['id']] ?? null;
            $key = 'answers.'.$q['id'];

            if ($q['type'] === 'checkboxes') {
                $value = array_values(array_intersect($q['options'], array_filter((array) $value, 'is_string')));
                $empty = $value === [];
            } else {
                $value = is_scalar($value) ? trim((string) $value) : '';
                $empty = $value === '';
            }

            if ($empty) {
                if ($q['required']) {
                    self::fail($key, 'Please answer: '.$q['label']);
                }

                continue;
            }

            if (is_string($value)) {
                $ok = match ($q['type']) {
                    'choice', 'dropdown' => in_array($value, $q['options'], true),
                    'rating', 'scale' => preg_match('/^[1-5]$/', $value) === 1,
                    'time' => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) === 1,
                    // Only a tick counts: there is no way to send "No".
                    'agree' => $value === 'Yes',
                    'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
                    'number' => is_numeric($value),
                    'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1,
                    'phone' => preg_match('/^\+?[0-9 ()-]{7,20}$/', $value) === 1,
                    default => true,
                };
                if (! $ok || mb_strlen($value) > ($q['type'] === 'long' ? 2000 : 300)) {
                    self::fail($key, 'Check your answer to: '.$q['label']);
                }
            }

            $answers[$q['id']] = $value;
        }

        return $answers;
    }

    private static function fail(string $key, string $message): never
    {
        throw ValidationException::withMessages([$key => $message]);
    }
}
