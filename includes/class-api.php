<?php

namespace ViewsForMetrika;

defined('ABSPATH') || exit;

/**
 * Yandex Metrika API calls. Errors come back as ['error' => text, 'code' => HTTP
 * status, 0 for a network error, -1 for a bad answer]; 401 and 403 mean the token.
 */
final class Api {
    const STAT_URL     = 'https://api-metrika.yandex.net/stat/v1/data';
    const COUNTERS_URL = 'https://api-metrika.yandex.net/management/v1/counters';
    const PAGE_LIMIT   = 100000; // the API's maximum
    const MAX_PAGES    = 10;
    const TIMEOUT      = 90; // all-time reports can take ~20 s

    /** One GET; the decoded body or an error */
    public static function get(string $url, array $params, string $token, int $timeout = self::TIMEOUT): array {
        $response = wp_remote_get($url . '?' . http_build_query($params), array(
            'timeout' => $timeout,
            'headers' => array('Authorization' => 'OAuth ' . $token),
        ));
        if (is_wp_error($response)) {
            /* translators: %s: the network error */
            return array('error' => sprintf(__('Metrika is unreachable: %s', 'views-for-metrika'), $response->get_error_message()), 'code' => 0);
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);
        unset($response);
        if (200 !== $code || !is_array($body)) {
            $message = is_array($body) && !empty($body['message']) ? (string) $body['message'] : __('unexpected answer', 'views-for-metrika');
            /* translators: 1: HTTP status, 2: Metrika's message */
            return array('error' => sprintf(__('Metrika answered %1$d: %2$s', 'views-for-metrika'), $code, $message), 'code' => $code ?: -1, 'message' => $message);
        }
        return array('body' => $body);
    }

    /** Counters the token can read: [id => ['name', 'site', 'created' => Y-m-d]] */
    public static function counters(string $token): array {
        $result = self::get(self::COUNTERS_URL, array('per_page' => 1000), $token, 30);
        if (isset($result['error'])) return $result;
        $counters = array();
        foreach ((array) ($result['body']['counters'] ?? array()) as $c) {
            if (empty($c['id'])) continue;
            $counters[(int) $c['id']] = array(
                'name'    => (string) ($c['name'] ?? ''),
                'site'    => (string) ($c['site2']['site'] ?? ($c['site'] ?? '')),
                'created' => substr((string) ($c['create_time'] ?? ''), 0, 10),
            );
        }
        return array('counters' => $counters);
    }

    /**
     * All rows of a one-dimension, one-metric report, page by page: rows [name => value].
     * Each page is reduced to that map at once: the decoded JSON is ~15 times larger.
     */
    public static function table(string $token, array $params, int $limit = self::PAGE_LIMIT, int $max_rows = 0): array {
        $rows = array();
        $sampled = false;
        for ($page = 0, $offset = 1; $page < self::MAX_PAGES; $page++) {
            $result = self::get(self::STAT_URL, $params + array('limit' => $limit, 'offset' => $offset), $token);
            if (isset($result['error'])) return $result;
            $body = $result['body'];
            unset($result);
            if (!isset($body['data'], $body['total_rows']) || !is_array($body['data'])) {
                return array('error' => __('Metrika answered 200: unexpected answer', 'views-for-metrika'), 'code' => -1);
            }
            foreach ($body['data'] as $row) {
                $name = (string) ($row['dimensions'][0]['name'] ?? '');
                $rows[$name] = ($rows[$name] ?? 0) + (int) ($row['metrics'][0] ?? 0);
            }
            $sampled = $sampled || !empty($body['sampled']);
            $total_rows = (int) $body['total_rows'];
            unset($body);
            $offset += $limit;
            if ($offset > $total_rows || ($max_rows && count($rows) >= $max_rows)) {
                return array('rows' => $rows, 'sampled' => $sampled);
            }
        }
        return array('error' => __('Too many rows in the Metrika answer', 'views-for-metrika'), 'code' => -1);
    }

    /**
     * As table(), but a report Metrika finds too heavy unsampled (all-time search
     * phrases with a host filter) is asked again at accuracy "high".
     */
    public static function table_or_sampled(string $token, array $params, int $limit, int $max_rows = 0): array {
        $result = self::table($token, $params + array('accuracy' => 'full'), $limit, $max_rows);
        if (400 === ($result['code'] ?? null) && false !== stripos($result['message'] ?? '', 'too complicated')) {
            $result = self::table($token, array('accuracy' => 'high') + $params, $limit, $max_rows);
        }
        return $result;
    }

    /** A filter expression value: Metrika strings are in single quotes */
    public static function quote(string $value): string {
        return "'" . str_replace(array('\\', "'"), array('\\\\', "\\'"), $value) . "'";
    }
}
