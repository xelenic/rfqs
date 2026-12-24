<?php

namespace App;

/**
 * The Procurement Evaluation's rating structure (2026-12-24): how its items
 * e and f (RFQ completed rate), g (successful calls a day), i (quotation
 * winning rate) and j (average completion time, hours) are rated, from 0
 * (Unacceptable) to 5 (Exceptional). STRUCTURE is the table as the form
 * prints it; the methods are what each band means.
 *
 * The form's bands leave gaps between them (90% and 91%, 24% and 25%): a
 * figure in a gap takes the lower band, so a band runs from its own lowest
 * figure up to the next one's — 90.5% is Low, 94.9% Neutral, 25% Excellent.
 * The one exception: any quotation won at all (above 0%) is at least Low.
 */
final class EvaluationRatings
{
    /**
     * Each rating, from worst to best: its name, and its stars (0 is the red dot).
     *
     * @var array<int, string>
     */
    public const LEVELS = [
        0 => 'Unacceptable',
        1 => 'Low',
        2 => 'Neutral',
        3 => 'Good',
        4 => 'Excellent',
        5 => 'Exceptional',
    ];

    /**
     * The rating structure as the form prints it: each measure, the items it
     * rates, and what each rating takes.
     *
     * @var array<string, array{label: string, items: array<int, string>, bands: array<int, string>}>
     */
    public const STRUCTURE = [
        'completedRate' => [
            'label' => 'RFQ Completed Rate',
            'items' => ['e', 'f'],
            'bands' => ['< 80%', 'Between 80–90%', 'Between 91–94%', 'Between 95–97%', 'Between 98–99%', '= 100%'],
        ],
        'callsPerDay' => [
            'label' => 'Successful calls Rate',
            'items' => ['g'],
            'bands' => ['< 8', '< 10', '< 15', '< 18', 'Between 18–20', '> 20'],
        ],
        'winRate' => [
            'label' => 'Quotation Winning Rate',
            'items' => ['i'],
            'bands' => ['0%', 'Between 1–5%', 'Between 6–8%', 'Between 9–14%', 'Between 15–24%', '> 25%'],
        ],
        'completionHours' => [
            'label' => 'Average RFQ completion Time',
            'items' => ['j'],
            'bands' => ['> 32 hours', '< 32 hours', '< 28 hours', '< 24 hours', '< 16 hours', '< 8 hours'],
        ],
    ];

    /**
     * Items e and f: RFQs completed as a percentage — 100% or more is
     * Exceptional.
     */
    public static function completedRate(float $percent): int
    {
        return match (true) {
            $percent >= 100 => 5,
            $percent >= 98 => 4,
            $percent >= 95 => 3,
            $percent >= 91 => 2,
            $percent >= 80 => 1,
            default => 0,
        };
    }

    /**
     * Item g: successful supplier calls a working day.
     */
    public static function callsPerDay(float $calls): int
    {
        return match (true) {
            $calls > 20 => 5,
            $calls >= 18 => 4,
            $calls >= 15 => 3,
            $calls >= 10 => 2,
            $calls >= 8 => 1,
            default => 0,
        };
    }

    /**
     * Item i: quotations won as a percentage — any win at all is at least Low.
     */
    public static function winRate(float $percent): int
    {
        return match (true) {
            $percent > 25 => 5,
            $percent >= 15 => 4,
            $percent >= 9 => 3,
            $percent >= 6 => 2,
            $percent > 0 => 1,
            default => 0,
        };
    }

    /**
     * Item j: the average completion time in hours — the quicker, the better;
     * 32 hours or more is Unacceptable.
     */
    public static function completionHours(float $hours): int
    {
        return match (true) {
            $hours < 8 => 5,
            $hours < 16 => 4,
            $hours < 24 => 3,
            $hours < 28 => 2,
            $hours < 32 => 1,
            default => 0,
        };
    }
}
