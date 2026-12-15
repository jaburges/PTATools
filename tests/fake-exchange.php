<?php
/**
 * A fake Exchange mailbox for the calendar series tests (and for clicking
 * through the Series tab locally with Graph mocked). Plain PHP, no WordPress.
 *
 * Models the Exchange behaviour the feature depends on: occurrence IDs embed
 * the occurrence's start time, so rewriting the schedule gives every date a
 * new ID; rewriting the schedule also brings back deleted dates and throws
 * away single-date exceptions.
 */

/**
 * Fake mailbox: weekly, absoluteMonthly and relativeMonthly patterns.
 */
class Fake_Exchange {
    public $masters = array();
    public $calls = array();
    public $forbid = false;
    public $can_edit = true;
    private $next = 1;

    public function handle($method, $url, array $body) {
        $this->calls[] = array('method' => $method, 'url' => $url, 'body' => $body);
        if ($this->forbid) {
            return array(403, array('error' => array('code' => 'ErrorAccessDenied', 'message' => 'Access is denied. Check credentials and try again.')));
        }
        $path = parse_url($url, PHP_URL_PATH);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        if ($method === 'POST' && preg_match('~/calendars/[^/]+/events$~', $path)) {
            $id = 'M' . $this->next++;
            $this->masters[$id] = array('event' => $body, 'deleted' => array(), 'exceptions' => array(), 'rev' => 1);
            return array(201, array('id' => $id, 'iCalUId' => 'uid-' . $id));
        }
        if ($method === 'GET' && preg_match('~/calendars/([^/]+)$~', $path, $cal)) {
            return array(200, array('id' => rawurldecode($cal[1]), 'name' => 'Calendar', 'canEdit' => $this->can_edit));
        }
        if ($method === 'GET' && preg_match('~/calendars/[^/]+/calendarView$~', $path)) {
            return array(200, array('value' => $this->calendar_view()));
        }
        if (!preg_match('~/events/([^/]+)(/instances)?$~', $path, $m)) {
            return array(400, array('error' => array('code' => 'BadRequest', 'message' => 'Unexpected ' . $path)));
        }
        $id = rawurldecode($m[1]);
        if (!empty($m[2])) {
            if (!isset($this->masters[$id])) {
                return array(404, array('error' => array('code' => 'ErrorItemNotFound', 'message' => 'Not found')));
            }
            return array(200, array('value' => $this->instances($id, $query['startDateTime'], $query['endDateTime'])));
        }
        if (isset($this->masters[$id])) {
            if ($method === 'PATCH') {
                if (isset($body['recurrence']) || isset($body['start'])) {
                    $this->masters[$id]['deleted'] = array();
                    $this->masters[$id]['exceptions'] = array();
                    $this->masters[$id]['rev']++;
                }
                $this->masters[$id]['event'] = array_merge($this->masters[$id]['event'], $body);
                return array(200, array('id' => $id));
            }
            if ($method === 'DELETE') {
                unset($this->masters[$id]);
                return array(204, array());
            }
            if ($method === 'GET') {
                return array(200, array_merge(array('id' => $id), $this->masters[$id]['event']));
            }
        }
        foreach ($this->masters as $mid => $master) {
            foreach ($this->all_dates($mid) as $date) {
                if ($this->occurrence_id($mid, $date) === $id && $method === 'DELETE') {
                    $this->masters[$mid]['deleted'][$date] = true;
                    return array(204, array());
                }
            }
        }
        return array(404, array('error' => array('code' => 'ErrorItemNotFound', 'message' => 'Not found')));
    }

    public function all_dates($mid) {
        $e = $this->masters[$mid]['event'];
        $p = $e['recurrence']['pattern'];
        $r = $e['recurrence']['range'];
        if ($p['type'] !== 'weekly') {
            $out = array();
            $month = new DateTime(substr($r['startDate'], 0, 7) . '-01');
            while ($month->format('Y-m-d') <= $r['endDate']) {
                if ($p['type'] === 'absoluteMonthly') {
                    $day = $month->format('Y-m-') . sprintf('%02d', $p['dayOfMonth']);
                } else {
                    $day = (new DateTime($p['index'] . ' ' . $p['daysOfWeek'][0] . ' of ' . $month->format('F Y')))->format('Y-m-d');
                }
                if ($day >= $r['startDate'] && $day <= $r['endDate']) {
                    $out[] = $day;
                }
                $month->modify('+' . (int) $p['interval'] . ' months');
            }
            return $out;
        }
        $days = array_flip($p['daysOfWeek']);
        $names = array('sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday');
        $out = array();
        $d = new DateTime($r['startDate']);
        $first_week = (clone $d)->modify('-' . $d->format('w') . ' days');
        while ($d->format('Y-m-d') <= $r['endDate']) {
            $week = (clone $d)->modify('-' . $d->format('w') . ' days');
            $n = (int) round(($week->getTimestamp() - $first_week->getTimestamp()) / 604800);
            if (isset($days[$names[(int) $d->format('w')]]) && $n % (int) $p['interval'] === 0) {
                $out[] = $d->format('Y-m-d');
            }
            $d->modify('+1 day');
        }
        return $out;
    }

    public function occurrence_id($mid, $date) {
        return 'OCC_' . $mid . '_' . $date . 'T' . substr($this->masters[$mid]['event']['start']['dateTime'], 11, 5);
    }

    /** Edit one date in Outlook (a single-occurrence exception). */
    public function make_exception($mid, $date, array $fields) {
        $this->masters[$mid]['exceptions'][$date] = $fields;
    }

    /** Delete one date in Outlook. */
    public function delete_in_outlook($mid, $date) {
        $this->masters[$mid]['deleted'][$date] = true;
    }

    public function instances($mid, $from = '1970-01-01T00:00:00Z', $until = '2100-01-01T00:00:00Z') {
        $e = $this->masters[$mid]['event'];
        $tz = new DateTimeZone('America/Los_Angeles');
        $out = array();
        foreach ($this->all_dates($mid) as $date) {
            if (!empty($this->masters[$mid]['deleted'][$date])) {
                continue;
            }
            $start = new DateTime($date . ' ' . substr($e['start']['dateTime'], 11, 8), $tz);
            $end = new DateTime($date . ' ' . substr($e['end']['dateTime'], 11, 8), $tz);
            $utc = (clone $start)->setTimezone(new DateTimeZone('UTC'));
            $iso = $utc->format('Y-m-d\TH:i:s\Z');
            if ($iso < $from || $iso >= $until) {
                continue;
            }
            $ex = $this->masters[$mid]['exceptions'][$date] ?? null;
            $out[] = array(
                'id'             => $this->occurrence_id($mid, $date),
                'subject'        => $ex['subject'] ?? $e['subject'],
                'start'          => array('dateTime' => $start->format('Y-m-d\TH:i:s.0000000'), 'timeZone' => 'Pacific Standard Time'),
                'end'            => array('dateTime' => $end->format('Y-m-d\TH:i:s.0000000'), 'timeZone' => 'Pacific Standard Time'),
                'location'       => array('displayName' => $ex['location'] ?? ($e['location']['displayName'] ?? '')),
                'isAllDay'       => false,
                'isCancelled'    => false,
                'seriesMasterId' => $mid,
                'type'           => $ex ? 'exception' : 'occurrence',
                'iCalUId'        => 'uid-' . $mid . '-' . $date . '-r' . $this->masters[$mid]['rev'],
                'originalStart'  => $iso,
            );
        }
        return $out;
    }

    /** calendarView for a pull sync: every master's live instances. */
    public function calendar_view() {
        $all = array();
        foreach (array_keys($this->masters) as $mid) {
            $all = array_merge($all, $this->instances($mid));
        }
        return $all;
    }

    public function count_calls($method, $needle = '') {
        $n = 0;
        foreach ($this->calls as $c) {
            if ($c['method'] === $method && ($needle === '' || strpos($c['url'], $needle) !== false)) {
                $n++;
            }
        }
        return $n;
    }

    public function last_call($method) {
        for ($i = count($this->calls) - 1; $i >= 0; $i--) {
            if ($this->calls[$i]['method'] === $method) {
                return $this->calls[$i];
            }
        }
        return null;
    }
}
