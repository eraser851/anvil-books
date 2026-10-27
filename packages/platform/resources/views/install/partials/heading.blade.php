{{--
    The top of a setup step: which step this is, and its heading. The step also
    goes into the sign-in panel's status line ("Setup · step 2 of 5").
      step   the step name (database, owner, one of the product's steps, or done)
      title  the heading
--}}
@use('Anvil\Platform\Install\Wizard')

@section('status', 'Setup · step '.Wizard::number($step).' of '.Wizard::total())

<div class="stack-sm">
    <p class="eyebrow">Step {{ Wizard::number($step) }} of {{ Wizard::total() }}</p>
    <h1>{{ $title }}</h1>
</div>
