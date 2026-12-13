<?php
declare(strict_types=1);

function get_dashboard_attendance_points(int $totalMembers, ?array $preloadedRecords = null): array
{
    $chartEnd = new DateTimeImmutable('today', new DateTimeZone('Asia/Manila'));
    $chartStart = $chartEnd->modify('-7 days');

    $records = [];
    $sourceRows = $preloadedRecords ?? store_list_attendance_between($chartStart->format('Y-m-d'), $chartEnd->format('Y-m-d'));
    foreach ($sourceRows as $record) {
        $dateKey = (string)($record['attendance_date'] ?? '');
        $records[$dateKey][$record['status'] ?? ''] = ($records[$dateKey][$record['status'] ?? ''] ?? 0) + 1;
    }

    $points = [];
    for ($day = $chartStart; $day <= $chartEnd; $day = $day->modify('+1 day')) {
        $dateKey = $day->format('Y-m-d');
        $dayCounts = $records[$dateKey] ?? [];
        $presentCount = (int)($dayCounts['Present'] ?? 0);
        $lateCount = (int)($dayCounts['Late'] ?? 0);
        $absentCount = (int)($dayCounts['Absent'] ?? 0);

        $points[] = [
            'date' => $dateKey,
            'label' => $day->format('m/d/Y'),
            'attendance' => $totalMembers > 0 ? round(($presentCount + $lateCount) * 100 / $totalMembers, 1) : 0,
            'present' => $totalMembers > 0 ? round($presentCount * 100 / $totalMembers, 1) : 0,
            'late' => $totalMembers > 0 ? round($lateCount * 100 / $totalMembers, 1) : 0,
            'absent' => $totalMembers > 0 ? round($absentCount * 100 / $totalMembers, 1) : 0,
        ];
    }

    return $points;
}
