{{--
    The top of a setup step: which step this is, and its heading. The count is said
    once, here; the sign-in panel's status line says "Setup".
      step   the step name (database, owner, one of the product's steps, or done)
      title  the heading
--}}
@use('Anvil\Platform\Install\Wizard')

@section('status', 'Setup')

<div class="stack-sm">
    <p class="eyebrow">Step {{ Wizard::number($step) }} of {{ Wizard::total() }}</p>
    <h1>{{ $title }}</h1>
</div>
