<?php

namespace Ushahidi\Addons\Reporting\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Ushahidi\Addons\Reporting\Services\AlertSender;
use Ushahidi\Addons\Reporting\Services\RegionScope;
use Ushahidi\Addons\Reporting\Services\ReportAccess;
use Ushahidi\Contracts\Permission;

/**
 * Early warning rules and recipients.
 *
 *   GET|POST v5/reports/alerts/rules        PUT|DELETE …/rules/{id}
 *   GET|POST v5/reports/alerts/recipients   PUT|DELETE …/recipients/{id}
 *   POST     v5/reports/alerts/recipients/{id}/test
 *
 * Needs Manage alert rules. Rules and the recipient list are shared by the
 * whole deployment, so users limited to some counties cannot change them.
 */
class AlertSettingsController extends ReportsController
{
    const RULE_FLAGS = ['send_email', 'send_sms', 'all_recipients', 'active'];

    public function rules(): JsonResponse
    {
        $this->requireManageAlerts();
        $chosen = DB::table('alert_rule_recipients')->get()->groupBy('rule_id');
        $rules = DB::table('alert_rules')->orderBy('id')->get()->map(function ($r) use ($chosen) {
            return $this->presentRule($r, ($chosen[$r->id] ?? collect())->pluck('recipient_id')->all());
        });
        return response()->json(['results' => $rules]);
    }

    public function storeRule(Request $request): JsonResponse
    {
        $this->requireManageAlerts();
        list($row, $recipients) = $this->ruleInput($request);
        $id = DB::table('alert_rules')->insertGetId($row + ['created_at' => time(), 'updated_at' => time()]);
        return $this->savedRule($id, $recipients, 201);
    }

    public function updateRule(Request $request, $id): JsonResponse
    {
        $this->requireManageAlerts();
        $this->find('alert_rules', $id);
        list($row, $recipients) = $this->ruleInput($request);
        DB::table('alert_rules')->where('id', $id)->update($row + ['updated_at' => time()]);
        return $this->savedRule((int) $id, $recipients, 200);
    }

    public function destroyRule($id): JsonResponse
    {
        $this->requireManageAlerts();
        $this->find('alert_rules', $id);
        DB::table('alert_rule_recipients')->where('rule_id', $id)->delete();
        DB::table('alert_events')->where('rule_id', $id)->whereNull('ended_at')->update(['ended_at' => time()]);
        DB::table('alert_rules')->where('id', $id)->delete();
        return response()->json(['deleted' => (int) $id]);
    }

    public function recipients(): JsonResponse
    {
        $this->requireManageAlerts();
        $rows = DB::table('alert_recipients')->orderBy('name')->get()->map([$this, 'presentRecipient']);
        return response()->json(['results' => $rows]);
    }

    public function storeRecipient(Request $request): JsonResponse
    {
        $this->requireManageAlerts();
        $id = DB::table('alert_recipients')->insertGetId(
            $this->recipientInput($request) + ['created_at' => time(), 'updated_at' => time()]
        );
        return response()->json($this->presentRecipient($this->find('alert_recipients', $id)), 201);
    }

    public function updateRecipient(Request $request, $id): JsonResponse
    {
        $this->requireManageAlerts();
        $this->find('alert_recipients', $id);
        DB::table('alert_recipients')->where('id', $id)
            ->update($this->recipientInput($request) + ['updated_at' => time()]);
        return response()->json($this->presentRecipient($this->find('alert_recipients', $id)));
    }

    public function destroyRecipient($id): JsonResponse
    {
        $this->requireManageAlerts();
        $this->find('alert_recipients', $id);
        DB::table('alert_rule_recipients')->where('recipient_id', $id)->delete();
        // nothing more is sent to a removed recipient
        DB::table('alert_deliveries')->where('recipient_id', $id)->where('status', '<>', 'sent')->delete();
        DB::table('alert_recipients')->where('id', $id)->delete();
        return response()->json(['deleted' => (int) $id]);
    }

    /** Send a test message now, so a gateway or mail relay problem is visible at once. */
    public function test($id, AlertSender $sender): JsonResponse
    {
        $user = $this->requireManageAlerts();
        $person = $this->find('alert_recipients', $id);
        $text = 'This is a test of PBO early warning alerts. No action is needed.';

        $results = [];
        foreach (['email' => $person->email, 'sms' => $person->phone] as $channel => $address) {
            if (!$address) {
                continue;
            }
            try {
                $sender->send($channel, $address, 'Early warning: test message', $text);
                $results[] = ['channel' => $channel, 'status' => 'sent', 'error' => null];
            } catch (\Throwable $e) {
                $results[] = ['channel' => $channel, 'status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 500)];
            }
        }
        (new ReportAccess())->log($user->id, 'alert:test', ['recipient_id' => (int) $id], count($results));

        return response()->json(['results' => $results]);
    }

    private function requireManageAlerts()
    {
        $authorizer = service('authorizer.post');
        $user = $authorizer->getUser();
        if (!$authorizer->acl->hasPermission($user, Permission::MANAGE_ALERT_RULES)
            || RegionScope::countiesFor($user) !== null) {
            abort(403, trans('errors.generic403'));
        }
        return $user;
    }

    private function find(string $table, $id)
    {
        $row = DB::table($table)->where('id', (int) $id)->first();
        if (!$row) {
            abort(404);
        }
        return $row;
    }

    private function ruleInput(Request $request): array
    {
        $in = $this->check($request, [
            'name' => 'required|string|max:150',
            'county' => 'nullable|string|max:100',
            'district' => 'nullable|string|max:100',
            'tag_id' => 'nullable|integer|exists:tags,id',
            'window_days' => 'required|integer|min:1|max:90',
            'multiplier' => 'required|numeric|min:1|max:100',
            'baseline_days' => 'required|integer|min:7|max:365',
            'min_count' => 'required|integer|min:1|max:10000',
            'cooldown_days' => 'required|integer|min:0|max:365',
            'send_email' => 'required|boolean',
            'send_sms' => 'required|boolean',
            'all_recipients' => 'required|boolean',
            'active' => 'required|boolean',
            'recipient_ids' => 'array',
            'recipient_ids.*' => 'integer|exists:alert_recipients,id',
        ]);
        $recipients = $in['all_recipients'] ? [] : array_unique(array_map('intval', $in['recipient_ids'] ?? []));
        unset($in['recipient_ids']);
        $in['county'] = (string) ($in['county'] ?? '');
        $in['district'] = (string) ($in['district'] ?? '');
        $in['tag_id'] = $in['tag_id'] ?? null;
        foreach (self::RULE_FLAGS as $flag) {
            $in[$flag] = (int) (bool) $in[$flag];
        }
        return [$in, $recipients];
    }

    private function savedRule(int $id, array $recipients, int $status): JsonResponse
    {
        DB::table('alert_rule_recipients')->where('rule_id', $id)->delete();
        foreach ($recipients as $recipient) {
            DB::table('alert_rule_recipients')->insert(['rule_id' => $id, 'recipient_id' => $recipient]);
        }
        return response()->json($this->presentRule($this->find('alert_rules', $id), array_values($recipients)), $status);
    }

    private function presentRule($r, array $recipientIds): array
    {
        $out = [
            'id' => (int) $r->id, 'name' => $r->name, 'county' => $r->county, 'district' => $r->district,
            'tag_id' => $r->tag_id === null ? null : (int) $r->tag_id,
            'window_days' => (int) $r->window_days, 'multiplier' => (float) $r->multiplier,
            'baseline_days' => (int) $r->baseline_days, 'min_count' => (int) $r->min_count,
            'cooldown_days' => (int) $r->cooldown_days,
        ];
        foreach (self::RULE_FLAGS as $flag) {
            $out[$flag] = (bool) $r->$flag;
        }
        return $out + ['recipient_ids' => array_map('intval', $recipientIds)];
    }

    private function recipientInput(Request $request): array
    {
        $request->merge(['phone' => preg_replace('/[\s\-()]/', '', (string) $request->input('phone')) ?: null]);
        $in = $this->check($request, [
            'name' => 'required|string|max:150',
            'email' => 'nullable|required_without:phone|email|max:150',
            'phone' => ['nullable', 'regex:/^\+?[0-9]{7,15}$/'],
            'active' => 'required|boolean',
        ]);
        return [
            'name' => $in['name'],
            'email' => $in['email'] ?? null,
            'phone' => $in['phone'] ?? null,
            'active' => (int) (bool) $in['active'],
        ];
    }

    public function presentRecipient($r): array
    {
        return [
            'id' => (int) $r->id, 'name' => $r->name, 'email' => $r->email,
            'phone' => $r->phone, 'active' => (bool) $r->active,
        ];
    }
}
