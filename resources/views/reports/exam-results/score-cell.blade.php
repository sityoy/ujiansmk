@php
    $final = $key === 'final';
    $score = $final ? ($result['final'] ?? null) : ($result['components'][$key] ?? null);
    $waiting = $result && $result['final'] === null && ($final || array_key_exists($key, $result['components']));
@endphp
<td @class(['final-score' => $final])>
    @if ($score !== null)
        {{ number_format($score, 2, ',', '.') }}
    @elseif ($waiting)
        <span class="pending">Menunggu koreksi</span>
    @else
        —
    @endif
</td>
