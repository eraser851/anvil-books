{{--
    The top of a setup step: which step this is, and its heading.
      step   the step name (database, owner, one of the product's steps, or done)
      title  the heading
--}}
@use('Anvil\Platform\Install\Wizard')

<div class="stack-sm">
    <p class="eyebrow">Step {{ Wizard::number($step) }} of {{ Wizard::total() }}</p>
    <h1>{{ $title }}</h1>
</div>
