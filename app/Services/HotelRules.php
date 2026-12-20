<?php

namespace App\Services;

use Illuminate\Support\Str;

class HotelRules
{
    public function floorForRoom(string|int $room): ?int
    {
        $room = (string) $room;

        return preg_match('/^([1-4])\d{2}$/', $room, $m) ? (int) $m[1] : null;
    }

    public function roomTypeForRoom(string|int $room): ?string
    {
        $last = (int) substr((string) $room, -1);

        return match ($last) {
            1, 2 => 'single',
            3, 4 => 'double',
            5 => 'family',
            default => null,
        };
    }

    public function typeRank(?string $type): int
    {
        return match (Str::lower((string) $type)) {
            'single' => 1,
            'double' => 2,
            'family' => 3,
            default => 0,
        };
    }

    public function isSuitable(array $booking, array $room, array $blockedFloors = [], array $blockedRooms = []): bool
    {
        if (($room['occupied_by'] ?? null) !== null) {
            return false;
        }
        if (($room['clean'] ?? false) !== true) {
            return false;
        }
        if (($room['cleaner_inside'] ?? false) === true) {
            return false;
        }

        $roomNumber = (string) ($room['room'] ?? '');
        $floor = (int) ($room['floor'] ?? $this->floorForRoom($roomNumber) ?? 0);
        if (in_array($floor, $blockedFloors, true)) {
            return false;
        }
        if (in_array($roomNumber, $blockedRooms, true)) {
            return false;
        }
        if (($booking['step_free'] ?? false) && $floor !== 1) {
            return false;
        }

        $requested = $booking['room_type'] ?? null;
        $actual = $room['type'] ?? $this->roomTypeForRoom($roomNumber);
        if ($this->typeRank($actual) < $this->typeRank($requested)) {
            return false;
        }

        // Explicit comment constraints. Extend with reviewed phrases from actual guest comments.
        $comment = Str::lower((string) ($booking['comment'] ?? ''));
        if ($this->requiresFloorOne($comment) && $floor !== 1) {
            return false;
        }
        if ($this->requiresQuiet($comment) && ! ($room['quiet'] ?? false)) {
            return false;
        }

        return true;
    }

    public function suitabilityReason(array $booking, array $room): array
    {
        $reasons = [];
        $floor = (int) ($room['floor'] ?? $this->floorForRoom($room['room'] ?? '') ?? 0);
        if (($booking['step_free'] ?? false) && $floor !== 1) {
            $reasons[] = 'Step-free guest must be on floor 1.';
        }
        if (($room['occupied_by'] ?? null) !== null) {
            $reasons[] = 'Room is occupied.';
        }
        if (($room['clean'] ?? false) !== true) {
            $reasons[] = 'Room is not clean.';
        }
        if (($room['cleaner_inside'] ?? false) === true) {
            $reasons[] = 'Cleaner is inside.';
        }
        $requested = $this->typeRank($booking['room_type'] ?? null);
        $actual = $this->typeRank($room['type'] ?? $this->roomTypeForRoom($room['room'] ?? ''));
        if ($actual < $requested) {
            $reasons[] = 'Room is smaller than booked.';
        }

        return $reasons;
    }

    private function requiresFloorOne(string $comment): bool
    {
        return Str::contains($comment, ['ground floor', 'floor 1', 'first floor']);
    }

    private function requiresQuiet(string $comment): bool
    {
        return Str::contains($comment, ['quiet room', 'away from lift', 'away from elevator']);
    }

    public function chooseRoom(array $booking, array $rooms, array $blockedFloors = [], array $blockedRooms = []): ?array
    {
        $eligible = array_values(array_filter($rooms, fn ($r) => $this->isSuitable($booking, $r, $blockedFloors, $blockedRooms)));
        usort($eligible, function ($a, $b) {
            // Prefer the smallest suitable upgrade to preserve larger rooms.
            $rankA = $this->typeRank($a['type'] ?? $this->roomTypeForRoom($a['room'] ?? ''));
            $rankB = $this->typeRank($b['type'] ?? $this->roomTypeForRoom($b['room'] ?? ''));

            return [$rankA, (int) ($a['floor'] ?? 0), (int) ($a['room'] ?? 0)]
                <=> [$rankB, (int) ($b['floor'] ?? 0), (int) ($b['room'] ?? 0)];
        });

        return $eligible[0] ?? null;
    }

    /**
     * @param  iterable<int, string>  $noticeTexts
     * @return array{floors: int[], rooms: string[]}
     */
    public function parseNoticeRestrictions(iterable $noticeTexts): array
    {
        $blockedFloors = [];
        $blockedRooms = [];

        foreach ($noticeTexts as $text) {
            $lower = Str::lower((string) $text);

            if (preg_match_all('/\b([1-4]\d{2})\b/', (string) $text, $roomMatches)) {
                foreach ($roomMatches[1] as $room) {
                    $blockedRooms[] = (string) $room;
                }
            }

            if (preg_match('/floor\s+([1-4])\b/', $lower, $floorMatch) && Str::contains($lower, ['above that floor', 'above floor', 'above this floor'])) {
                $baseFloor = (int) $floorMatch[1];
                for ($f = $baseFloor + 1; $f <= 4; $f++) {
                    $blockedFloors[] = $f;
                }
            } elseif (preg_match('/above\s+floor\s+([1-4])\b/', $lower, $aboveMatch)) {
                $baseFloor = (int) $aboveMatch[1];
                for ($f = $baseFloor + 1; $f <= 4; $f++) {
                    $blockedFloors[] = $f;
                }
            }
        }

        return [
            'floors' => array_values(array_unique($blockedFloors)),
            'rooms' => array_values(array_unique($blockedRooms)),
        ];
    }
}
