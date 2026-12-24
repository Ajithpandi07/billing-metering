    <section id="daily-usage">
        <h2>Daily usage totals</h2>
        <p><strong>{{ number_format($todayUnits) }}</strong> units today (UTC). This section refreshes every five seconds while the page is visible.</p>
        <div class="table-scroll"><table>
            <thead><tr><th>Customer</th><th>Date</th><th>Subscription ID</th><th class="number">Events</th><th class="number">Units</th><th>Recomputed at (UTC)</th></tr></thead>
            <tbody>@foreach ($aggregates as $aggregate)
                <tr><td>{{ $aggregate->customer->name }}</td><td>{{ $aggregate->usage_date->format('d M Y') }}</td><td>{{ $aggregate->subscription_id }}</td><td class="number">{{ number_format($aggregate->event_count) }}</td><td class="number">{{ number_format($aggregate->total_units) }}</td><td>{{ $aggregate->aggregated_at->utc()->format('d M Y H:i:s') }}</td></tr>
            @endforeach</tbody>
        </table></div>
        <div class="pagination">@if ($aggregates->previousPageUrl())<a href="{{ $aggregates->appends(['events_page' => $eventsPage])->previousPageUrl() }}">Previous</a>@endif<span class="muted">Page {{ $aggregates->currentPage() }} of {{ $aggregates->lastPage() }}</span>@if ($aggregates->hasMorePages())<a href="{{ $aggregates->appends(['events_page' => $eventsPage])->nextPageUrl() }}">Next</a>@endif</div>
    </section>
