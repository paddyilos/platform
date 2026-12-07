<?php

namespace Ushahidi\Addons\Reporting\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Ushahidi\Addons\Reporting\Services\ReportAccess;
use Ushahidi\Addons\Reporting\Services\SpikeDetector;

/**
 * Replays a rule over past data, once a day, to show how often it would have
 * alerted. Sends and records nothing. Options override the rule's values.
 */
class BacktestSpikesCommand extends Command
{
    protected $signature = 'reporting:backtest-spikes {from : yyyy-mm-dd} {to : yyyy-mm-dd}
        {--rule= : Rule id (default: the first rule)}
        {--window= : Window days} {--multiplier=} {--baseline= : Baseline days} {--min= : Minimum count}';

    protected $description = 'Count the alerts a rule would have raised over a past period';

    public function handle()
    {
        $query = DB::table('alert_rules')->orderBy('id');
        $rule = $this->option('rule') ? $query->where('id', $this->option('rule'))->first() : $query->first();
        if (!$rule) {
            $this->error('No such rule');
            return 1;
        }
        foreach (['window' => 'window_days', 'multiplier' => 'multiplier', 'baseline' => 'baseline_days', 'min' => 'min_count'] as $option => $field) {
            if ($this->option($option) !== null) {
                $rule->$field = $this->option($option);
            }
        }
        $from = strtotime($this->argument('from') . ' UTC');
        $to = strtotime($this->argument('to') . ' UTC');
        if (!$from || !$to || $to < $from) {
            $this->error('Give two dates, earliest first');
            return 1;
        }

        $detector = new SpikeDetector(new ReportAccess());
        $last = $open = $alerts = [];
        for ($day = $from; $day <= $to; $day += SpikeDetector::DAY) {
            $now = [];
            foreach ($detector->evaluate($rule, $day) as $key => $found) {
                if (!$found['spike']) {
                    continue;
                }
                $now[$key] = true;
                if (!isset($open[$key]) && ($last[$key] ?? 0) <= $day - $rule->cooldown_days * SpikeDetector::DAY) {
                    $last[$key] = $day;
                    $alerts[] = [gmdate('Y-m-d', $day), $found['county'], $found['district'], $found['count'], $found['expected']];
                }
            }
            $open = $now;
        }

        $this->table(['Date', 'County', 'District', 'Reports', 'Usual'], $alerts);
        $months = max(1, ($to - $from) / (30.4 * SpikeDetector::DAY));
        $this->info(sprintf('%d alerts, about %.1f a month', count($alerts), count($alerts) / $months));
        return 0;
    }
}
