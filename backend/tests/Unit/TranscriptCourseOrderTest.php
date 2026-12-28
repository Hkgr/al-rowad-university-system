<?php

namespace Tests\Unit;

use App\Support\TranscriptCourseOrder;
use Tests\TestCase;

final class TranscriptCourseOrderTest extends TestCase
{
    public function test_order_is_by_first_appearance_across_periods_and_scoped_by_exact_number(): void
    {
        $row = fn ($number, $code, $term, $total) => [
            'D' => ['value' => $term], 'E' => ['value' => $code], 'H' => ['value' => $number],
            'L' => ['value' => $total], 'I' => ['value' => 'Private Name'],
        ];
        $rows = [
            1 => $row('S01', 'HEADER', null, null),
            2 => $row('S01 ', ' z1 ', 3, null),
            3 => $row('S02', 'A1', 1, 90),
            4 => $row('S01', 'A1', 1, 0),
            5 => $row('S02', 'Z1', 1, 80),
            6 => $row('S01', 'Z1', 4, 95),
            7 => $row('', 'NOT-A-COURSE', 1, null),
            8 => $row('S01', ' ', 1, null),
        ];
        $bytes = TranscriptCourseOrder::compile($rows);
        $this->assertStringNotContainsString('Private Name', $bytes);
        $this->assertStringNotContainsString('S01', $bytes);
        $this->assertCount(2, json_decode($bytes, true, flags: JSON_THROW_ON_ERROR));
        $rows[2] = $row('S01', 'Z1', 1, 75);
        $this->assertSame($bytes, TranscriptCourseOrder::compile($rows));

        $path = tempnam(sys_get_temp_dir(), 'order-');
        try {
            file_put_contents($path, $bytes);
            $order = new TranscriptCourseOrder($path, hash('sha256', $bytes));
            $this->assertSame(['Z1' => 0, 'A1' => 1], $order->ranks(' S01'));
            $this->assertSame(['A1' => 0, 'Z1' => 1], $order->ranks('S02'));
            $this->assertSame([], $order->ranks('s01'));
            $this->assertSame([], $order->ranks('S03'));
            $this->assertSame([], $order->ranks(null));
            $this->assertSame([0, ' z1'], TranscriptCourseOrder::sortKey($order->ranks('S01'), ' z1'));
            file_put_contents($path, 'tampered');
            $this->assertSame([], $order->ranks('S01'));
        } finally {
            unlink($path);
        }
        $this->assertSame([], $order->ranks('S01'));
    }
}
