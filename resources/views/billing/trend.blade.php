{{-- Expects $days: 30 rows of date and units, ending today. --}}
@php
    $days = collect($days);
    $peak = max(1, $days->max('units'));
    // Round the axis up to 1, 2 or 5 times a power of ten.
    $power = 10 ** (strlen((string) $peak) - 1);
    $top = collect([1, 2, 5, 10])->map(fn($step) => $step * $power)->first(fn($value) => $value >= $peak);
    $x = fn($index) => round(52 + $index * 636 / 29, 1);
    $y = fn($units) => round(170 - 150 * $units / $top, 1);
    $points = $days->map(fn($day, $index) => $x($index).','.$y($day['units']));
    $date = fn($value) => \Carbon\CarbonImmutable::parse($value)->format('d M');
@endphp
<style>
.chart{position:relative}
.chart svg{display:block;width:100%;height:auto}
.chart text{font-size:8.5px;fill:var(--muted)}
.tip{position:absolute;top:0;transform:translateX(-50%);background:#122f35;color:white;border-radius:6px;padding:5px 9px;font-size:13px;pointer-events:none;white-space:nowrap}
@media(max-width:760px){.chart text{font-size:18px}.chart .minor{display:none}}
</style>
<div class="chart" id="trend" tabindex="0" role="img" aria-label="Units used per day over the last 30 days. The table below lists every value.">
    <svg viewBox="0 0 700 200">
        @foreach([0, $top / 2, $top] as $tick)
            <line x1="52" x2="688" y1="{{ $y($tick) }}" y2="{{ $y($tick) }}" stroke="#e6eded"/>
            <text x="46" y="{{ $y($tick) + 4 }}" text-anchor="end">{{ number_format($tick) }}</text>
        @endforeach
        @foreach([0, 10, 20, 29] as $index)
            <text class="{{ in_array($index, [10, 20]) ? 'minor' : '' }}" x="{{ $x($index) }}" y="192" text-anchor="{{ $index === 29 ? 'end' : ($index ? 'middle' : 'start') }}">{{ $date($days[$index]['date']) }}</text>
        @endforeach
        <polyline points="{{ $points->take(29)->implode(' ') }}" fill="none" stroke="#2a78d6" stroke-width="2" stroke-linejoin="round"/>
        <polyline points="{{ $points->slice(28)->implode(' ') }}" fill="none" stroke="#2a78d6" stroke-width="2" stroke-dasharray="4 4"/>
        <g class="cursor" hidden><line y1="20" y2="170" stroke="#506873"/><circle r="4.5" fill="#2a78d6" stroke="white" stroke-width="2"/></g>
    </svg>
    <div class="tip" hidden></div>
</div>
<details><summary>Show as table</summary><div class="scroll"><table><thead><tr><th>Date</th><th>Units</th></tr></thead>
    <tbody>@foreach($days as $index => $day)<tr data-x="{{ $x($index) }}" data-y="{{ $y($day['units']) }}"><td>{{ $date($day['date']) }}</td><td>{{ number_format($day['units']) }}</td></tr>@endforeach</tbody></table></div></details>
<script>
(() => {
    const chart = document.getElementById('trend'), cursor = chart.querySelector('.cursor'), tip = chart.querySelector('.tip');
    const rows = [...chart.parentElement.querySelectorAll('tr[data-x]')];
    let active = rows.length - 1;
    const show = index => {
        active = Math.max(0, Math.min(rows.length - 1, index));
        const {x, y} = rows[active].dataset, line = cursor.querySelector('line'), dot = cursor.querySelector('circle');
        line.setAttribute('x1', x); line.setAttribute('x2', x); dot.setAttribute('cx', x); dot.setAttribute('cy', y);
        tip.textContent = `${rows[active].cells[0].textContent}: ${rows[active].cells[1].textContent} units`;
        tip.style.left = `${Math.max(12, Math.min(88, x / 7))}%`;
        cursor.removeAttribute('hidden'); tip.hidden = false;
    };
    const hide = () => { cursor.setAttribute('hidden', ''); tip.hidden = true; };
    chart.addEventListener('pointermove', event => {
        const box = chart.getBoundingClientRect();
        show(Math.round(((event.clientX - box.left) * 700 / box.width - 52) * 29 / 636));
    });
    chart.addEventListener('pointerleave', hide);
    chart.addEventListener('focus', () => show(active));
    chart.addEventListener('blur', hide);
    chart.addEventListener('keydown', event => {
        const step = {ArrowLeft: -1, ArrowRight: 1}[event.key];
        if (step) { event.preventDefault(); show(active + step); }
    });
})();
</script>
