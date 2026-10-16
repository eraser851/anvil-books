{{--
    The top of a setup step: which step this is, and its heading.
      step   the step name (database, owner, business, chart or done)
      title  the heading
--}}
@use('App\Install\Wizard')

<div class="stack-sm">
    <p class="eyebrow">Step {{ Wizard::number($step) }} of {{ Wizard::TOTAL }}</p>
    <h1>{{ $title }}</h1>
</div>
