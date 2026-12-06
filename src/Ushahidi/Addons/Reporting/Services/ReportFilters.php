<?php

namespace Ushahidi\Addons\Reporting\Services;

use Carbon\Carbon;
use InvalidArgumentException;

/**
 * The filters every report and export understands. Dates filter on when the
 * incident happened (occurred_at), as unix seconds or a date; a plain `to`
 * date covers that whole day. Archived reports are left out unless asked for.
 */
class ReportFilters
{
    const CHANNELS = ['sms', 'web', 'imported'];

    public $from;            // ?int
    public $to;              // ?int
    public $county;          // string[]
    public $district;        // string[]
    public $channel;         // string[]
    public $status;          // string[]
    public $incidentStatus;  // string[]
    public $formId;          // int[]
    public $tagId;           // int[]
    public $includeArchived = false;

    public static function fromArray(array $in): self
    {
        $f = new self();
        $f->from = self::time($in['from'] ?? null, false);
        $f->to = self::time($in['to'] ?? null, true);
        $f->county = self::strings($in['county'] ?? null);
        $f->district = self::strings($in['district'] ?? null);
        $f->channel = self::strings($in['channel'] ?? null);
        foreach ($f->channel as $c) {
            if (!in_array($c, self::CHANNELS, true)) {
                throw new InvalidArgumentException("Unknown channel '$c'");
            }
        }
        $f->status = self::strings($in['status'] ?? null);
        $f->incidentStatus = self::strings($in['incident_status'] ?? null);
        $f->formId = self::ints($in['form_id'] ?? null);
        $f->tagId = self::ints($in['tag_id'] ?? null);
        $f->includeArchived = filter_var($in['include_archived'] ?? false, FILTER_VALIDATE_BOOLEAN);
        return $f;
    }

    /**
     * Parse request query parameters. Invalid values (unknown channel, bad
     * date) abort with a 422 so every endpoint answers the same way.
     */
    public static function fromRequest(\Illuminate\Http\Request $request): self
    {
        try {
            return self::fromArray($request->query());
        } catch (InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }
    }

    public function toArray(): array
    {
        return array_filter([
            'from' => $this->from,
            'to' => $this->to,
            'county' => $this->county,
            'district' => $this->district,
            'channel' => $this->channel,
            'status' => $this->status,
            'incident_status' => $this->incidentStatus,
            'form_id' => $this->formId,
            'tag_id' => $this->tagId,
            'include_archived' => $this->includeArchived ?: null,
        ], function ($v) {
            return $v !== null && $v !== [];
        });
    }

    private static function strings($v): array
    {
        if ($v === null || $v === '') {
            return [];
        }
        $out = [];
        foreach ((array) $v as $item) {
            foreach (explode(',', (string) $item) as $part) {
                if (trim($part) !== '') {
                    $out[] = trim($part);
                }
            }
        }
        return array_values(array_unique($out));
    }

    private static function ints($v): array
    {
        return array_values(array_unique(array_map('intval', self::strings($v))));
    }

    private static function time($value, bool $endOfDay): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value) || ctype_digit((string) $value)) {
            return (int) $value;
        }
        try {
            $t = Carbon::parse($value, 'UTC');
        } catch (\Throwable $e) {
            throw new InvalidArgumentException("Invalid date '$value'");
        }
        if ($endOfDay && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value)) {
            $t = $t->endOfDay();
        }
        return $t->getTimestamp();
    }
}
