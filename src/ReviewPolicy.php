<?php

namespace Leaflow\Cloud;

use InvalidArgumentException;

final class ReviewPolicy
{
    public const KEY = 'leaflow-cloud.review_policy';
    public const DEFAULTS = '{"scope":["discussion","reply","edit"],"categories":["spam","fraud","harassment","privacy","sexual","violence"],"rules":[],"mode":"strict"}';
    private const CATEGORIES = ['spam', 'fraud', 'harassment', 'privacy', 'sexual', 'violence', 'hate', 'offensive'];

    public static function parse(mixed $value): array
    {
        $policy = is_string($value) ? json_decode($value, true, 8) : null;
        if (!is_array($policy) || count($policy) !== 4 ||
            !in_array($policy['mode'] ?? null, ['strict', 'project'], true)) {
            throw new InvalidArgumentException();
        }
        foreach (['scope' => ['discussion', 'reply', 'edit'], 'categories' => self::CATEGORIES, 'rules' => null] as $key => $allowed) {
            $list = $policy[$key] ?? null;
            if (!is_array($list) || !array_is_list($list) || count($list) > ($allowed ? count($allowed) : 16)) {
                throw new InvalidArgumentException();
            }
            foreach ($list as $i => $item) {
                if (!is_string($item) || ($allowed && !in_array($item, $allowed, true)) ||
                    !preg_match('/\S/u', $item) || mb_strlen($item) > 500) {
                    throw new InvalidArgumentException();
                }
                $policy[$key][$i] = trim($item);
            }
            if (count(array_unique($policy[$key])) !== count($list)) {
                throw new InvalidArgumentException();
            }
        }
        if (!$policy['scope'] || (!$policy['categories'] && !$policy['rules'])) {
            throw new InvalidArgumentException();
        }
        return $policy;
    }

    public static function checks(array $policy): array
    {
        $checks = ['categories' => $policy['categories']];
        foreach ($policy['rules'] as $description) {
            // Keep rule IDs stable across reorderings.
            $checks['rules']['forum_'.substr(hash('sha256', $description), 0, 24)] = $description;
        }
        return $checks;
    }

    // Only project mode may clear a below-threshold category match.
    public static function decide(array $policy, array $result): array
    {
        $checks = self::checks($policy);
        $priority = $result['review_priority'] ?? null;
        if (!ServiceAccount::isUuid($result['id'] ?? null) || !in_array($priority, ['none', 'normal', 'urgent'], true)) {
            return ['error', []];
        }
        $matched = $uncertain = [];
        $canClear = $policy['mode'] === 'project' && $priority === 'none';
        foreach (['categories' => $checks['categories'], 'rules' => array_keys($checks['rules'] ?? [])] as $group => $keys) {
            $values = $result[$group] ?? null;
            if (!is_array($values) || count($values) !== count($keys)) {
                return ['error', []];
            }
            foreach ($keys as $index => $key) {
                $entry = $values[$key] ?? [];
                $verdict = $entry['verdict'] ?? null;
                $label = $group === 'categories' ? $key : '#'.($index + 1);
                if ($verdict === 'uncertain') {
                    $uncertain[] = $label;
                } elseif ($verdict === 'match') {
                    $matched[] = $label;
                    $canClear = $canClear && $group === 'categories' && in_array($entry['severity'] ?? null, ['low','medium'], true);
                } elseif ($verdict !== 'no_match') {
                    return ['error', []];
                }
            }
        }
        $overall = $result['verdict'] ?? null;
        if ($overall === 'uncertain' || $uncertain) {
            return ['uncertain', array_merge($matched, $uncertain)];
        }
        if ($overall === 'match' && $matched) {
            return $canClear ? ['no_match', []] : ['match', $matched];
        }
        return $overall === 'no_match' && !$matched && $priority === 'none' ? ['no_match', []] : ['error', []];
    }
}
