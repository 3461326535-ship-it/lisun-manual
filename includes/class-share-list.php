<?php
if (!defined('ABSPATH')) exit;

/** Read the bounded option log without renaming or rewriting historical entries. */
final class Lisun_Manual_Share_List {
    private static function owners($customers) {
        $owners = [];
        foreach ($customers as $name => $data) {
            if (!empty($data['share_id'])) {
                $owners['id:' . $data['share_id']] = (string) $name;
            }
            // Only the original pre-upgrade account may claim unkeyed log rows.
            $legacy = $data['legacy_username'] ?? (empty($data['share_id']) ? $name : '');
            if ((string) $legacy !== '') $owners['name:' . $legacy] = (string) $name;
        }
        return $owners;
    }

    private static function owner($row, $owners, $customers) {
        $key = !empty($row['share_id']) ? 'id:' . $row['share_id'] : 'name:' . ($row['username'] ?? '');
        $name = $owners[$key] ?? null;
        if ($name !== null && empty($row['share_id']) && ($row['time'] ?? '') < ($customers[$name]['created'] ?? '')) {
            return null; // Legacy name was previously used by a different account.
        }
        return $name;
    }

    public static function backfill($customers, $logs) {
        $owners = self::owners($customers);
        $counts = [];
        foreach ($logs as $row) {
            if (!is_array($row) || empty($row['time'])) continue;
            $name = self::owner($row, $owners, $customers);
            if ($name === null) continue;
            $counts[$name] = ($counts[$name] ?? 0) + 1;
            $customers[$name]['last_visit'] = max($row['time'], $customers[$name]['last_visit'] ?? '');
        }
        foreach ($customers as $name => &$data) {
            // Log retention is bounded; never lower a lifetime counter.
            $data['visit_count'] = max((int) ($data['visit_count'] ?? 0), $counts[$name] ?? 0);
            $data['last_visit'] = $data['last_visit'] ?? null;
        }
        unset($data);
        return $customers;
    }

    private static function matches_search($name, $data, $search) {
        if ($search === '') return true;
        foreach (array_merge([$name, $data['serial'] ?? ''], (array) ($data['product_models'] ?? [])) as $v) {
            if (stripos((string) $v, $search) !== false) return true;
        }
        foreach (Lisun_Manual_Customer::get_model_terms($data) as $term) {
            if (stripos($term->name, $search) !== false || stripos($term->slug, $search) !== false) return true;
        }
        return false;
    }

    public static function accounts($customers, $scope, $filters) {
        $matches = [];
        foreach ($customers as $name => $data) {
            $type = $data['type'] ?? '';
            if ($scope !== 'both' && $scope !== $type) continue;
            if ($filters['type'] !== '' && $filters['type'] !== $type) continue;
            $visited = !empty($data['first_visit']) || !empty($data['last_visit']) || ($data['visit_count'] ?? 0) > 0;
            if ($filters['visited'] !== '' && $filters['visited'] !== ($visited ? 'yes' : 'no')) continue;
            if (!self::matches_search($name, $data, $filters['search'])) continue;
            $matches[$name] = $data;
        }
        uksort($matches, static function ($a, $b) use ($matches) {
            return strcmp($matches[$b]['created'] ?? '', $matches[$a]['created'] ?? '')
                ?: strnatcmp($matches[$b]['serial'] ?? '', $matches[$a]['serial'] ?? '')
                ?: strcmp((string) $a, (string) $b);
        });
        return $matches;
    }

    public static function logs($customers, $logs, $scope, $filters, &$options) {
        $owners = self::owners($customers);
        $matches = [];
        $options = ['users' => [], 'models' => [], 'titles' => []];
        foreach ($logs as $row) {
            if (!is_array($row)) continue;
            $name = self::owner($row, $owners, $customers);
            if ($scope !== 'both' && ($name === null || ($customers[$name]['type'] ?? '') !== $scope)) continue;
            $row['original_username'] = (string) ($row['username'] ?? '');
            if ($name === null) {
                $name = $row['original_username'];
                while (isset($customers[$name])) $name .= '（历史账号）';
            }
            $row['username'] = $name;
            $model = (string) ($row['product_model'] ?? '');
            $title = (string) ($row['post_title'] ?? '');
            foreach (['users' => $name, 'models' => $model, 'titles' => $title] as $key => $value) {
                if ($value !== '') $options[$key][$value] = $value;
            }
            if ($filters['user'] !== '' && $filters['user'] !== $name) continue;
            if ($filters['model'] !== '' && $filters['model'] !== $model) continue;
            if ($filters['title'] !== '' && $filters['title'] !== $title) continue;
            $day = substr((string) ($row['time'] ?? ''), 0, 10);
            if ($filters['from'] !== '' && $day < $filters['from']) continue;
            if ($filters['to'] !== '' && $day > $filters['to']) continue;
            $matches[] = $row;
        }
        foreach ($options as &$values) sort($values, SORT_NATURAL | SORT_FLAG_CASE);
        unset($values);
        usort($matches, static function ($a, $b) {
            return strcmp($b['time'] ?? '', $a['time'] ?? '');
        });
        return $matches;
    }
}
