<?php
declare(strict_types=1);

function get_dashboard_attendance_points(PDO $pdo, int $totalMembers): array
{
    $chartEnd = new DateTimeImmutable('today', new DateTimeZone('Asia/Manila'));
    $chartStart = $chartEnd->modify('-7 days');
    $stmt = $pdo->prepare("
        SELECT attendance_date,
               SUM(status = 'Present') AS present_count,
               SUM(status = 'Late') AS late_count,
               SUM(status = 'Absent') AS absent_count
        FROM attendance
        WHERE attendance_date BETWEEN ? AND ?
        GROUP BY attendance_date
    ");
    $stmt->execute([
        $chartStart->format('Y-m-d'),
        $chartEnd->format('Y-m-d'),
    ]);

    $records = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $record) {
        $records[$record['attendance_date']] = $record;
    }

    $points = [];
    for ($day = $chartStart; $day <= $chartEnd; $day = $day->modify('+1 day')) {
        $dateKey = $day->format('Y-m-d');
        $record = $records[$dateKey] ?? [];
        $presentCount = (int)($record['present_count'] ?? 0);
        $lateCount = (int)($record['late_count'] ?? 0);
        $absentCount = (int)($record['absent_count'] ?? 0);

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
