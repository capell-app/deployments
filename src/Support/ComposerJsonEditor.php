<?php

declare(strict_types=1);

namespace Capell\Deployments\Support;

use InvalidArgumentException;

/**
 * Edits composer.json as text so only the touched requirement changes.
 *
 * Decoding and re-encoding a customer's composer.json rewrites every empty
 * object as a list, escapes non-ASCII text and reflows its indentation, which
 * produces an invalid schema and a whole-file diff. This editor finds the
 * member to change and splices the text around it, leaving every other byte
 * as it was. It reads only the top-level object and one level below it.
 */
final class ComposerJsonEditor
{
    public function setRequirement(string $json, string $name, string $constraint): string
    {
        $root = $this->object($json, $this->skipWhitespace($json, 0));
        $require = $this->find($root['members'], 'require');
        $encodedConstraint = $this->encode($constraint);

        if ($require === null) {
            [$top, $unit] = $this->indentation($json, $root['members']);

            return $this->insertMember($json, $root, 'require', "{\n" . $top . $unit . $this->encode($name) . ': ' . $encodedConstraint . "\n" . $top . '}');
        }

        $inner = $this->object($json, $require['valStart']);
        $existing = $this->find($inner['members'], $name);

        if ($existing !== null) {
            return substr_replace($json, $encodedConstraint, $existing['valStart'], $existing['valEnd'] - $existing['valStart']);
        }

        return $this->insertMember($json, $inner, $name, $encodedConstraint, $this->lineIndent($json, $require['keyStart']), $this->indentation($json, $root['members'])[1]);
    }

    /**
     * @param  list<string>  $names
     */
    public function removeRequirements(string $json, array $names): string
    {
        foreach ($names as $name) {
            $root = $this->object($json, $this->skipWhitespace($json, 0));
            $require = $this->find($root['members'], 'require');

            if ($require === null || $json[$require['valStart']] !== '{') {
                continue;
            }

            $inner = $this->object($json, $require['valStart']);
            $index = $this->indexOf($inner['members'], $name);

            if ($index !== null) {
                $json = $this->removeMember($json, $inner, $index);
            }
        }

        return $json;
    }

    public function addRepository(string $json, string $url): string
    {
        $root = $this->object($json, $this->skipWhitespace($json, 0));
        $repositories = $this->find($root['members'], 'repositories');
        [$top, $unit] = $this->indentation($json, $root['members']);
        $entry = fn (string $indent): string => "{\n" . $indent . $unit . '"type": "vcs",' . "\n" . $indent . $unit . '"url": ' . $this->encode($url) . "\n" . $indent . '}';

        if ($repositories === null) {
            return $this->insertMember($json, $root, 'repositories', "[\n" . $top . $unit . $entry($top . $unit) . "\n" . $top . ']');
        }

        $start = $repositories['valStart'];

        if ($json[$start] === '{') {
            $inner = $this->object($json, $start);
            $name = 'capell-' . substr(hash('sha256', $url), 0, 8);

            return $this->insertMember($json, $inner, $name, $entry($this->lineIndent($json, $repositories['keyStart']) . $unit), $this->lineIndent($json, $repositories['keyStart']), $unit);
        }

        $array = $this->array($json, $start);
        $base = $this->lineIndent($json, $repositories['keyStart']);
        $elementIndent = $base . $unit;

        if ($array['elements'] === []) {
            return substr_replace($json, "[\n" . $elementIndent . $entry($elementIndent) . "\n" . $base . ']', $start, $array['end'] - $start + 1);
        }

        $last = $array['elements'][array_key_last($array['elements'])];

        return substr_replace($json, ",\n" . $elementIndent . $entry($elementIndent), $last['end'], 0);
    }

    /** True when a repositories entry already points at the URL. */
    public function hasRepository(string $json, string $url): bool
    {
        $composer = json_decode($json, associative: true);
        $repositories = is_array($composer) && is_array($composer['repositories'] ?? null) ? $composer['repositories'] : [];

        foreach ($repositories as $repository) {
            if (is_array($repository) && ($repository['url'] ?? null) === $url) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{members: list<array{key: string, keyStart: int, valStart: int, valEnd: int}>, start: int, end: int}  $object
     */
    private function insertMember(string $json, array $object, string $key, string $value, ?string $baseIndent = null, ?string $unit = null): string
    {
        $text = $this->encode($key) . ': ' . $value;
        $members = $object['members'];

        if ($members === []) {
            $base = $baseIndent ?? '';
            $unit ??= '    ';

            return substr_replace($json, "\n" . $base . $unit . $text . "\n" . $base, $object['start'] + 1, $object['end'] - $object['start'] - 1);
        }

        $last = $members[array_key_last($members)];
        $multiline = str_contains(substr($json, $object['start'], $last['keyStart'] - $object['start']), "\n");

        if (! $multiline) {
            return substr_replace($json, ',' . str_replace(["\n", '    '], '', $text), $last['valEnd'], 0);
        }

        return substr_replace($json, ",\n" . $this->lineIndent($json, $last['keyStart']) . $text, $last['valEnd'], 0);
    }

    /**
     * @param  array{members: list<array{key: string, keyStart: int, valStart: int, valEnd: int}>, start: int, end: int}  $object
     */
    private function removeMember(string $json, array $object, int $index): string
    {
        $members = $object['members'];
        $member = $members[$index];

        if (count($members) === 1) {
            return substr_replace($json, '', $object['start'] + 1, $object['end'] - $object['start'] - 1);
        }

        if ($index > 0) {
            $previous = $members[$index - 1];

            return substr_replace($json, '', $previous['valEnd'], $member['valEnd'] - $previous['valEnd']);
        }

        return substr_replace($json, '', $member['keyStart'], $members[1]['keyStart'] - $member['keyStart']);
    }

    /**
     * @param  list<array{key: string, keyStart: int, valStart: int, valEnd: int}>  $members
     * @return array{key: string, keyStart: int, valStart: int, valEnd: int}|null
     */
    private function find(array $members, string $key): ?array
    {
        $index = $this->indexOf($members, $key);

        return $index === null ? null : $members[$index];
    }

    /**
     * @param  list<array{key: string, keyStart: int, valStart: int, valEnd: int}>  $members
     */
    private function indexOf(array $members, string $key): ?int
    {
        foreach ($members as $index => $member) {
            if ($member['key'] === $key) {
                return $index;
            }
        }

        return null;
    }

    /**
     * @param  list<array{key: string, keyStart: int, valStart: int, valEnd: int}>  $members
     * @return array{0: string, 1: string} The indent of a top-level member's line, repeated as the unit.
     */
    private function indentation(string $json, array $members): array
    {
        $indent = $members === [] ? '' : $this->lineIndent($json, $members[0]['keyStart']);

        return ['', $indent === '' ? '    ' : $indent];
    }

    /** The whitespace that starts the line holding the position, or an empty string. */
    private function lineIndent(string $json, int $position): string
    {
        $lineStart = strrpos(substr($json, 0, $position), "\n");
        $prefix = substr($json, $lineStart === false ? 0 : $lineStart + 1, $position - ($lineStart === false ? 0 : $lineStart + 1));

        return trim($prefix, " \t") === '' ? $prefix : '';
    }

    private function encode(string $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * @return array{members: list<array{key: string, keyStart: int, valStart: int, valEnd: int}>, start: int, end: int}
     */
    private function object(string $json, int $start): array
    {
        throw_unless(($json[$start] ?? '') === '{', InvalidArgumentException::class, 'composer.json must hold a JSON object.');

        $members = [];
        $i = $this->skipWhitespace($json, $start + 1);

        while (($json[$i] ?? '') !== '}') {
            throw_unless(($json[$i] ?? '') === '"', InvalidArgumentException::class, 'composer.json is not valid JSON.');
            $keyEnd = $this->stringEnd($json, $i);
            $key = json_decode(substr($json, $i, $keyEnd - $i), associative: true, flags: JSON_THROW_ON_ERROR);
            $colon = $this->skipWhitespace($json, $keyEnd);
            throw_unless(($json[$colon] ?? '') === ':', InvalidArgumentException::class, 'composer.json is not valid JSON.');
            $valStart = $this->skipWhitespace($json, $colon + 1);
            $valEnd = $this->valueEnd($json, $valStart);
            $members[] = ['key' => is_string($key) ? $key : '', 'keyStart' => $i, 'valStart' => $valStart, 'valEnd' => $valEnd];
            $i = $this->skipWhitespace($json, $valEnd);

            if (($json[$i] ?? '') === ',') {
                $i = $this->skipWhitespace($json, $i + 1);
            }
        }

        return ['members' => $members, 'start' => $start, 'end' => $i];
    }

    /**
     * @return array{elements: list<array{start: int, end: int}>, start: int, end: int}
     */
    private function array(string $json, int $start): array
    {
        throw_unless(($json[$start] ?? '') === '[', InvalidArgumentException::class, 'composer.json is not valid JSON.');

        $elements = [];
        $i = $this->skipWhitespace($json, $start + 1);

        while (($json[$i] ?? '') !== ']') {
            $end = $this->valueEnd($json, $i);
            $elements[] = ['start' => $i, 'end' => $end];
            $i = $this->skipWhitespace($json, $end);

            if (($json[$i] ?? '') === ',') {
                $i = $this->skipWhitespace($json, $i + 1);
            }
        }

        return ['elements' => $elements, 'start' => $start, 'end' => $i];
    }

    private function valueEnd(string $json, int $start): int
    {
        $character = $json[$start] ?? '';

        if ($character === '"') {
            return $this->stringEnd($json, $start);
        }

        if ($character === '{' || $character === '[') {
            $depth = 0;
            $length = strlen($json);

            for ($i = $start; $i < $length; $i++) {
                $c = $json[$i];

                if ($c === '"') {
                    $i = $this->stringEnd($json, $i) - 1;
                } elseif ($c === '{' || $c === '[') {
                    $depth++;
                } elseif (($c === '}' || $c === ']') && --$depth === 0) {
                    return $i + 1;
                }
            }

            throw new InvalidArgumentException('composer.json is not valid JSON.');
        }

        $length = strlen($json);
        $i = $start;

        while ($i < $length && ! in_array($json[$i], [',', '}', ']', ' ', "\t", "\n", "\r"], true)) {
            $i++;
        }

        throw_if($i === $start, InvalidArgumentException::class, 'composer.json is not valid JSON.');

        return $i;
    }

    private function stringEnd(string $json, int $start): int
    {
        $length = strlen($json);

        for ($i = $start + 1; $i < $length; $i++) {
            if ($json[$i] === '\\') {
                $i++;
            } elseif ($json[$i] === '"') {
                return $i + 1;
            }
        }

        throw new InvalidArgumentException('composer.json is not valid JSON.');
    }

    private function skipWhitespace(string $json, int $i): int
    {
        $length = strlen($json);

        while ($i < $length && in_array($json[$i], [' ', "\t", "\n", "\r"], true)) {
            $i++;
        }

        return $i;
    }
}
