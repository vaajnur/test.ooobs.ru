<?php
declare(strict_types=1);

/**
 * CRM + 1C client merge (Business Systems test task).
 *
 * Fetches every page of both sources, normalizes contacts, drops invalid
 * and spam records, detects shared ("service") contacts that tie together
 * 3+ otherwise unrelated records, merges the rest transitively and returns
 * the aggregated clients plus statistics.
 *
 * Pure PHP 8.2+ with the curl/json extensions. No dependencies.
 */

const SOURCE_BASE = 'https://test.ooobs.ru/api/v3';
const SERVICE_MIN_RECORDS = 3;
const MIN_CLIENT_AMOUNT = 200; // amendment: hide "small stuff" (<200) from clients[]
const HTTP_TIMEOUT = 15;

function auth_token(): string
{
    return getenv('AUTH_TOKEN') ?: 'ooobs-task-2026';
}

function http_get_json(string $url): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => HTTP_TIMEOUT,
        CURLOPT_HTTPHEADER => [
            'X-Auth-Token: ' . auth_token(),
            'Accept: application/json',
            'User-Agent: ooobs-merge-task-php/1.0',
        ],
    ]);
    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($body === false || $status !== 200) {
        throw new RuntimeException("GET $url failed: status=$status $error");
    }
    $data = json_decode($body, true);
    if (!is_array($data)) {
        throw new RuntimeException("GET $url returned invalid JSON");
    }
    return $data;
}

/** Fetch all pages of one source, following total_pages. */
function fetch_source(string $name): array
{
    $first = http_get_json(SOURCE_BASE . "/$name?page=1");
    $items = $first['items'] ?? [];
    $totalPages = max(1, (int)($first['total_pages'] ?? 1));
    for ($page = 2; $page <= $totalPages; $page++) {
        $data = http_get_json(SOURCE_BASE . "/$name?page=$page");
        foreach ($data['items'] ?? [] as $item) {
            $items[] = $item;
        }
    }
    return $items;
}

/** Return +7XXXXXXXXXX or null. Accepts 8/7 + 10 digits and bare 10 digits. */
function norm_phone(mixed $raw): ?string
{
    if ($raw === null) {
        return null;
    }
    $digits = preg_replace('/\D+/', '', (string)$raw);
    if ($digits === null) {
        return null;
    }
    if (strlen($digits) === 11 && ($digits[0] === '8' || $digits[0] === '7')) {
        $digits = '7' . substr($digits, 1);
    } elseif (strlen($digits) === 10 && $digits[0] === '9') {
        $digits = '7' . $digits;
    }
    if (strlen($digits) === 11 && $digits[0] === '7') {
        return '+' . $digits;
    }
    return null;
}

function norm_email(mixed $raw): ?string
{
    if ($raw === null) {
        return null;
    }
    $value = strtolower(trim((string)$raw));
    if ($value !== '' && preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $value)) {
        return $value;
    }
    return null;
}

function parse_ts(mixed $value): int
{
    if (!$value) {
        return 0;
    }
    $ts = strtotime((string)$value);
    return $ts === false ? 0 : $ts;
}

/** @return array{0: list<array>, 1: int} */
function crm_records(array $items): array
{
    $records = [];
    $dropped = 0;
    foreach ($items as $item) {
        if (strtolower(trim((string)($item['status'] ?? ''))) === 'spam') {
            $dropped++;
            continue;
        }
        $phone = norm_phone($item['phone'] ?? null);
        $email = norm_email($item['email'] ?? null);
        if ($phone === null && $email === null) {
            $dropped++;
            continue;
        }
        $records[] = [
            'source' => 'crm',
            'uid' => (string)($item['id'] ?? ''),
            'name' => trim((string)($item['name'] ?? '')),
            'phones' => $phone !== null ? [$phone] : [],
            'emails' => $email !== null ? [$email] : [],
            'amount' => (int)($item['amount'] ?? 0),
            'ts' => parse_ts($item['updated_at'] ?? null),
        ];
    }
    return [$records, $dropped];
}

/** @return array{0: list<array>, 1: int} */
function erp_records(array $items): array
{
    $records = [];
    $dropped = 0;
    foreach ($items as $item) {
        $contacts = $item['contacts'] ?? [];
        $phones = [];
        foreach ($contacts['phones'] ?? [] as $raw) {
            $phone = norm_phone($raw);
            if ($phone !== null) {
                $phones[$phone] = true;
            }
        }
        $emails = [];
        foreach ($contacts['emails'] ?? [] as $raw) {
            $email = norm_email($raw);
            if ($email !== null) {
                $emails[$email] = true;
            }
        }
        if (!$phones && !$emails) {
            $dropped++;
            continue;
        }
        $records[] = [
            'source' => 'erp',
            'uid' => (string)($item['code'] ?? ''),
            'name' => trim((string)($item['full_name'] ?? '')),
            'phones' => array_keys($phones),
            'emails' => array_keys($emails),
            'amount' => (int)($item['balance'] ?? 0),
            'ts' => parse_ts($item['changed'] ?? null),
        ];
    }
    return [$records, $dropped];
}

/** Contact key => list of record indexes. */
function contact_index(array $records): array
{
    $index = [];
    foreach ($records as $idx => $record) {
        foreach ($record['phones'] as $phone) {
            $index['phone:' . $phone][] = $idx;
        }
        foreach ($record['emails'] as $email) {
            $index['email:' . $email][] = $idx;
        }
    }
    return $index;
}

function record_contact_keys(array $record): array
{
    $keys = [];
    foreach ($record['phones'] as $phone) {
        $keys[] = 'phone:' . $phone;
    }
    foreach ($record['emails'] as $email) {
        $keys[] = 'email:' . $email;
    }
    return $keys;
}

function dsu_find(array &$parent, int $x): int
{
    while ($parent[$x] !== $x) {
        $parent[$x] = $parent[$parent[$x]];
        $x = $parent[$x];
    }
    return $x;
}

function dsu_union(array &$parent, int $a, int $b): void
{
    $ra = dsu_find($parent, $a);
    $rb = dsu_find($parent, $b);
    if ($ra !== $rb) {
        $parent[$rb] = $ra;
    }
}

/**
 * A contact is service/shared when it appears on 3+ records and those
 * records stay split into 3+ groups once the contact itself is removed
 * (i.e. it is the only thing tying them together). Genuine duplicates such
 * as ivan@x.ru are also linked by a phone, so they remain merged.
 *
 * @return array<string, true>
 */
function detect_service_contacts(array $records): array
{
    $index = contact_index($records);
    $candidates = [];
    foreach ($index as $contact => $idxs) {
        if (count($idxs) >= SERVICE_MIN_RECORDS) {
            $candidates[$contact] = $idxs;
        }
    }

    $service = [];
    $changed = true;
    while ($changed) {
        $changed = false;
        foreach ($candidates as $contact => $idxs) {
            if (isset($service[$contact])) {
                continue;
            }
            $parent = [];
            foreach ($idxs as $i) {
                $parent[$i] = $i;
            }
            $byContact = [];
            foreach ($idxs as $i) {
                foreach (record_contact_keys($records[$i]) as $key) {
                    if ($key === $contact || isset($service[$key])) {
                        continue;
                    }
                    if (isset($byContact[$key])) {
                        dsu_union($parent, $i, $byContact[$key]);
                    } else {
                        $byContact[$key] = $i;
                    }
                }
            }
            $roots = [];
            foreach ($idxs as $i) {
                $roots[dsu_find($parent, $i)] = true;
            }
            if (count($roots) >= SERVICE_MIN_RECORDS) {
                $service[$contact] = true;
                $changed = true;
            }
        }
    }
    return $service;
}

/** @return array{0: list<array>, 1: int} */
function merge_clients(array $records, array $service): array
{
    $parent = [];
    foreach (array_keys($records) as $i) {
        $parent[$i] = $i;
    }
    $byContact = [];
    foreach ($records as $i => $record) {
        foreach (record_contact_keys($record) as $key) {
            if (isset($service[$key])) {
                continue;
            }
            if (isset($byContact[$key])) {
                dsu_union($parent, $i, $byContact[$key]);
            } else {
                $byContact[$key] = $i;
            }
        }
    }

    $groups = [];
    foreach (array_keys($records) as $i) {
        $groups[dsu_find($parent, $i)][] = $i;
    }

    $clients = [];
    foreach ($groups as $idxs) {
        $members = array_map(fn ($i) => $records[$i], $idxs);
        usort($members, function ($a, $b) {
            if ($a['ts'] === $b['ts']) {
                return ($b['source'] === 'crm' ? 1 : 0) <=> ($a['source'] === 'crm' ? 1 : 0);
            }
            return $a['ts'] <=> $b['ts'];
        });
        $latest = $members[count($members) - 1];

        $phones = [];
        $emails = [];
        $sources = [];
        $amount = 0;
        foreach ($members as $member) {
            $amount += $member['amount'];
            $sources[$member['source']] = true;
            foreach ($member['phones'] as $phone) {
                if (!isset($service['phone:' . $phone])) {
                    $phones[$phone] = true;
                }
            }
            foreach ($member['emails'] as $email) {
                if (!isset($service['email:' . $email])) {
                    $emails[$email] = true;
                }
            }
        }
        $phoneList = array_keys($phones);
        $emailList = array_keys($emails);
        sort($phoneList, SORT_STRING);
        sort($emailList, SORT_STRING);
        $sourceList = array_keys($sources);
        sort($sourceList, SORT_STRING);

        $clients[] = [
            'name' => $latest['name'],
            'phones' => $phoneList,
            'emails' => $emailList,
            'amount' => $amount,
            'sources' => $sourceList,
        ];
    }

    usort($clients, function ($a, $b) {
        return [$a['sources'], $a['name'], $a['amount']] <=> [$b['sources'], $b['name'], $b['amount']];
    });

    return [$clients, count($records) - count($clients)];
}

function build_result(): array
{
    $crmItems = fetch_source('crm');
    $erpItems = fetch_source('erp');

    [$crm, $crmDropped] = crm_records($crmItems);
    [$erp, $erpDropped] = erp_records($erpItems);
    $records = array_merge($crm, $erp);

    $service = detect_service_contacts($records);
    [$clients, $duplicatesMerged] = merge_clients($records, $service);

    // Amendment from the client: do not include clients whose total amount < 200.
    // duplicates_merged is intentionally computed before this rule.
    $clients = array_values(array_filter(
        $clients,
        static fn (array $client): bool => $client['amount'] >= MIN_CLIENT_AMOUNT
    ));

    return [
        'clients' => $clients,
        'stats' => [
            'crm_fetched' => count($crmItems),
            'erp_fetched' => count($erpItems),
            'records_dropped' => $crmDropped + $erpDropped,
            'duplicates_merged' => $duplicatesMerged,
            'unique_clients' => count($clients),
        ],
    ];
}
