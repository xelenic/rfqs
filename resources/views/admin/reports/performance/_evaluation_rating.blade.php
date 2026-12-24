{{--
    One rating on the Procurement Evaluation (App\EvaluationRatings): a red
    dot for Unacceptable, else a star a level, with its name — or "Not
    rated" when there's nothing to rate.

    Expects: $level (int 0–5, or null).
--}}
@if ($level === null)
    <span class="evaluation-rating evaluation-rating-none">Not rated</span>
@else
    <span class="evaluation-rating evaluation-rating-{{ $level }}" title="{{ \App\EvaluationRatings::LEVELS[$level] }}">
        @if ($level === 0)
            <i class="bi bi-circle-fill evaluation-rating-dot" aria-hidden="true"></i>
        @else
            <span class="evaluation-rating-stars" aria-hidden="true">@for ($star = 0; $star < $level; $star++)<i class="bi bi-star-fill"></i>@endfor</span>
        @endif
        {{ \App\EvaluationRatings::LEVELS[$level] }}
    </span>
@endif
