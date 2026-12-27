{{--
    Why what you owe is not what payables hold, said by where the difference is from
    (App\Bills\WhatYouOweReport, "What a difference comes from").
      report, date, accountName, total
--}}
@use('App\Bills\WhatYouOweReport')
@use('App\Http\Books\Figures')
@use('App\Http\Sales\Settling')
@php
    $figures = 'The total is '.Settling::words($report->owedMinor()).'; '.$accountName.' holds '.Settling::words($report->payablesMinor).' on '.Figures::words($date).'.';
    $apart = array_map(static fn (array $row): string => $row['vendor'].' ('.$total($row['difference_minor']).')', $report->apart());
    $who = $apart === [] ? '' : ' They differ for '.implode(', ', $apart).'.';
@endphp
@if ($report->from === WhatYouOweReport::BEFORE_THE_START)
    <div class="notice info" role="status"><strong>This is before bills began, on <time datetime="{{ $report->startDate }}">{{ Figures::words($report->startDate) }}</time>.</strong> {{ $figures }} For a day before the start date the ledger alone is the record: of the bills from then, only those still owed at the start were carried in.</div>
@elseif ($report->from === WhatYouOweReport::CARRIED_IN)
    <div class="notice warning" role="status"><strong>Carried-in bills don't match payables.</strong> {{ $figures.$who }} What was carried in is not what {{ $accountName }} held from before the start date, or an entry from then was reversed since. @can('record-expenses')<a href="{{ route('bills-settings.carry-in') }}">Compare them vendor by vendor</a>.@else The owner compares them in Settings, Bills.@endcan</div>
@else
    <div class="notice danger" role="alert"><strong>The total doesn't equal {{ $accountName }}.</strong> {{ $figures.$who }} The bills, payments and credits and the ledger have come apart. Whoever keeps Anvil Books running can find where with <code>php artisan anvil:documents:check</code>.</div>
@endif
