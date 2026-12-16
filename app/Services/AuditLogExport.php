<?php

namespace App\Services;

use App\Enums\AuditKind;
use App\Models\AuditLog;
use Illuminate\Support\Collection;

/**
 * The audit log as CSV (REQ13): UTF-8 with a BOM, so Excel reads the Arabic, written 500 rows at a
 * time so a long log never sits in memory.
 */
class AuditLogExport
{
    private const CHUNK = 500;

    public function __construct(private readonly AuditLogger $audit, private readonly AuditSubjects $subjects) {}

    /**
     * @param  array<string, mixed>  $filters  see AuditLogger::listQuery()
     */
    public function write(array $filters): void
    {
        $file = fopen('php://output', 'w');
        fwrite($file, "\xEF\xBB\xBF");
        $this->row($file, array_map(fn (string $column) => __("audit.columns.{$column}"), ['at', 'actor', 'kind', 'action', 'subject_type', 'subject', 'changes', 'ip']));

        $this->audit->listQuery($filters)->reorder()->chunkByIdDesc(self::CHUNK, function (Collection $logs) use ($file): void {
            $this->subjects->attach($logs);

            foreach ($logs as $log) {
                $kind = AuditKind::of($log->action);
                $this->row($file, [
                    $log->created_at->copy()->setTimezone(AuditLogger::TIMEZONE)->format('Y-m-d H:i:s'),
                    $log->actor?->name ?? __('audit.system'),
                    $kind === null ? '' : __("audit.kinds.{$kind->value}"),
                    $log->action,
                    $log->subject_type,
                    $log->currentLabel ?? $log->subject_label ?? ($log->subject_id === null ? '' : "#{$log->subject_id}"),
                    $this->changes($log),
                    (string) $log->ip,
                ]);
            }
        });

        fclose($file);
    }

    /**
     * "field: old ← new", one per changed field.
     */
    private function changes(AuditLog $log): string
    {
        $before = $log->before ?? [];
        $after = $log->after ?? [];
        $lines = [];

        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $field) {
            $lines[] = $field.': '.$this->text($before[$field] ?? null).' ← '.$this->text($after[$field] ?? null);
        }

        return implode(' | ', $lines);
    }

    private function text(mixed $value): string
    {
        return match (true) {
            $value === null, $value === '' => '-',
            is_bool($value) => $value ? 'true' : 'false',
            is_array($value) => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            default => (string) $value,
        };
    }

    /**
     * A cell that starts like a formula gets a leading quote: names and notes come from people, and
     * a spreadsheet would run "=HYPERLINK(…)".
     *
     * @param  resource  $file
     * @param  list<string>  $cells
     */
    private function row($file, array $cells): void
    {
        fputcsv($file, array_map(fn (string $cell) => preg_match('/^[=+\-@\t\r]/', $cell) === 1 ? "'".$cell : $cell, $cells), escape: '');
    }
}
