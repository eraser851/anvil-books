@extends('anvil-ui::layouts.app')

@use('Anvil\Ui\Icon')

@section('title', 'Design system')
@section('eyebrow', 'Development')
@section('heading', 'Design system')

@section('actions')
    <a class="button secondary small" href="{{ route('appearance.edit') }}">Change the look</a>
@endsection

@section('content')
    <div class="stack-lg">
        <p class="muted">Every component in the current theme. Switch theme and mode with the buttons at the top of the page to check each one.</p>

        {{-- Typography --}}
        <section class="panel" aria-labelledby="d-type">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">Text</p>
                    <h2 id="d-type">Typography</h2>
                </div>
            </div>
            <div class="type-sample">
                <h1>Heading one, the page title</h1>
                <h2>Heading two, a section</h2>
                <h3>Heading three, a group</h3>
                <h4>Heading four, a label</h4>
                <p>Body text is easy to read at any size. A <a href="#d-type">link looks like this</a>, and <code>code looks like this</code>.</p>
                <p class="muted">Secondary text is for captions, hints and labels.</p>
                <p>Amounts line up in columns: <span class="amount">$1,234.56</span> and <span class="amount">$987.65</span>.</p>
            </div>
        </section>

        {{-- Buttons --}}
        <section class="panel" aria-labelledby="d-buttons">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">Actions</p>
                    <h2 id="d-buttons">Buttons</h2>
                </div>
            </div>
            <div class="stack">
                <div class="cluster">
                    <button type="button" class="button primary">Save invoice</button>
                    <button type="button" class="button secondary">Cancel</button>
                    <button type="button" class="button danger">Delete draft</button>
                    <a class="button secondary" href="#d-buttons">A link styled as a button</a>
                </div>
                <div class="cluster">
                    <button type="button" class="button primary small">Small primary</button>
                    <button type="button" class="button secondary small">Small secondary</button>
                    <button type="button" class="button primary" disabled>Disabled</button>
                </div>
                <p class="help">One filled button per screen. Everything else is secondary.</p>
            </div>
        </section>

        {{-- Fields --}}
        <section class="panel" aria-labelledby="d-fields">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">Forms</p>
                    <h2 id="d-fields">Inputs</h2>
                </div>
            </div>
            <div class="stack">
                <div class="form-grid">
                    <div class="field">
                        <label for="d-client">Client name</label>
                        <input id="d-client" type="text" value="Sample client" autocomplete="off">
                        <p class="help" id="d-client-help">As it appears on the invoice.</p>
                    </div>
                    <div class="field">
                        <label for="d-email">Email address</label>
                        <input id="d-email" type="email" value="not an email" aria-invalid="true" aria-describedby="d-email-error">
                        <p class="error" id="d-email-error">Enter an address like name@example.com.</p>
                    </div>
                    <div class="field">
                        <label for="d-terms">Payment terms</label>
                        <select id="d-terms">
                            <option>Due on receipt</option>
                            <option selected>Net 15</option>
                            <option>Net 30</option>
                        </select>
                    </div>
                    <div class="field">
                        <label for="d-date">Due date</label>
                        <input id="d-date" type="date" value="2026-11-15">
                    </div>
                    <div class="field">
                        <label for="d-locked">Invoice number</label>
                        <input id="d-locked" type="text" value="INV-0042" disabled>
                    </div>
                    <div class="field">
                        <label for="d-color">Accent color</label>
                        <div class="color-field">
                            <input id="d-color" type="color" value="#1d5fbf" aria-label="Pick an accent color">
                            <input type="text" value="#1d5fbf" aria-label="Accent color as a hex value">
                        </div>
                    </div>
                </div>
                <div class="field">
                    <label for="d-notes">Notes</label>
                    <textarea id="d-notes" placeholder="Anything the client should know"></textarea>
                </div>
                <fieldset class="field">
                    <legend>Send by</legend>
                    <div class="choice-row">
                        <label class="choice"><input type="radio" name="d-send" checked> Email</label>
                        <label class="choice"><input type="radio" name="d-send"> Print</label>
                    </div>
                </fieldset>
                <label class="choice"><input type="checkbox" checked> Send a copy to me</label>
            </div>
        </section>

        {{-- Table and status pills. One tag style (PM18): .status and .pill are in sentence case,
             with the words exactly as written here; the stylesheet adds no capitals. --}}
        <section class="panel" aria-labelledby="d-table">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">Receivables</p>
                    <h2 id="d-table">Table and status pills</h2>
                </div>
                <button type="button" class="button primary small">New invoice</button>
            </div>
            <div class="table-wrap">
                <table class="table-stack">
                    <caption>Sample invoices</caption>
                    <thead>
                        <tr>
                            <th scope="col">Invoice</th>
                            <th scope="col">Client</th>
                            <th scope="col">Status</th>
                            <th scope="col" class="numeric">Amount</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td data-label="Invoice">INV-0042</td>
                            <td data-label="Client">Sample client</td>
                            <td data-label="Status"><span class="status success">Paid</span></td>
                            <td class="numeric main-amount" data-label="Amount">$1,240.00</td>
                        </tr>
                        <tr>
                            <td data-label="Invoice">INV-0043</td>
                            <td data-label="Client">Another client</td>
                            <td data-label="Status"><span class="status warning">Due soon</span></td>
                            <td class="numeric main-amount" data-label="Amount">$860.50</td>
                        </tr>
                        <tr aria-selected="true">
                            <td data-label="Invoice">INV-0044</td>
                            <td data-label="Client">Third client</td>
                            <td data-label="Status"><span class="status">Sent</span></td>
                            <td class="numeric main-amount" data-label="Amount">$2,975.00</td>
                        </tr>
                        <tr>
                            <td data-label="Invoice">INV-0041</td>
                            <td data-label="Client">Fourth client</td>
                            <td data-label="Status"><span class="status danger">Overdue</span></td>
                            <td class="numeric main-amount" data-label="Amount">$415.25</td>
                        </tr>
                        <tr>
                            <td data-label="Invoice">INV-0045</td>
                            <td data-label="Client">Fifth client</td>
                            <td data-label="Status"><span class="status neutral">Draft</span></td>
                            <td class="numeric main-amount" data-label="Amount">$120.00</td>
                        </tr>
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="3">Total</td>
                            <td class="numeric main-amount" data-label="Amount">$5,610.75</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            <p class="help">The highlighted row is selected.</p>
        </section>

        {{-- Notices --}}
        <section class="panel" aria-labelledby="d-notices">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">Feedback</p>
                    <h2 id="d-notices">Notices</h2>
                </div>
            </div>
            <div class="stack">
                <div class="notice info" role="status">
                    <strong>For your information</strong>
                    Finalized invoices cannot be edited. Corrections are new records. <a href="#d-notices">Learn more</a>.
                </div>
                <div class="notice success" role="status">
                    <strong>Saved</strong>
                    Invoice INV-0042 was marked as paid.
                </div>
                <div class="notice warning" role="status">
                    <strong>Needs attention</strong>
                    Two invoices are due within the next three days.
                </div>
                <div class="notice danger" role="alert">
                    <strong>Could not send</strong>
                    The email server did not accept the message. Nothing was sent.
                </div>
            </div>
        </section>

        {{-- Cards --}}
        <section aria-labelledby="d-cards">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">Layout</p>
                    <h2 id="d-cards">Cards</h2>
                </div>
            </div>
            <div class="stat-strip">
                <div>
                    <p>Outstanding</p>
                    <strong>$4,250.50</strong>
                    <small>3 invoices</small>
                </div>
                <div>
                    <p>Paid this month</p>
                    <strong>$1,240.00</strong>
                    <small>1 invoice</small>
                </div>
                <div>
                    <p>Overdue</p>
                    <strong>$415.25</strong>
                    <small>1 invoice</small>
                </div>
            </div>
            <div class="grid-2">
                <div class="panel">
                    <h3>A card</h3>
                    <p class="muted">Cards are separated by a hairline, never by heavy shadows.</p>
                </div>
                <div class="panel">
                    <div class="empty-state">
                        <strong>No bills yet</strong>
                        Bills you record will be listed here.
                    </div>
                </div>
            </div>
        </section>

        {{-- Navigation --}}
        <section class="panel" aria-labelledby="d-nav">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">Navigation</p>
                    <h2 id="d-nav">Tabs, breadcrumbs and disclosures</h2>
                </div>
            </div>
            <div class="stack">
                <nav class="breadcrumb" aria-label="Breadcrumb">
                    <ol>
                        <li><a href="{{ url('/') }}">Home</a></li>
                        <li><a href="#d-nav">Receivables</a></li>
                        <li aria-current="page">Invoice INV-0042</li>
                    </ol>
                </nav>
                <nav aria-label="Invoice sections">
                    <ul class="tabs">
                        <li><a href="#d-nav" aria-current="page">Details</a></li>
                        <li><a href="#d-nav">Payments</a></li>
                        <li><a href="#d-nav">History</a></li>
                    </ul>
                </nav>
                <details class="disclosure">
                    <summary>More about this invoice</summary>
                    <p>Details stay behind a disclosure so a page can answer one question first.</p>
                </details>
                <p class="help">The rail on the left is the main navigation (on a phone, the menu at the top). The current page is marked there.</p>
            </div>
        </section>

        {{-- ===== The ledger's components (packages/ui/resources/css/figures.css) ===== --}}

        {{-- Chips --}}
        <section class="panel" aria-labelledby="d-chips">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">The ledger</p>
                    <h2 id="d-chips">Chips</h2>
                </div>
            </div>
            <div class="stack">
                <div class="chips">
                    <span class="chip ok">Posted</span>
                    <span class="chip off">Out of balance</span>
                    <span class="chip warn">Draft</span>
                    <span class="chip accent">Customer</span>
                    <span class="chip">Retired</span>
                    <span class="chip">Reversed by <a href="#d-chips">J-0054</a></span>
                </div>
                <p class="help">The word says the state and the color repeats it. Only a state that needs a look, such as Draft or Out of balance, starts with a dot.</p>
            </div>
        </section>

        {{-- Lock line --}}
        <section class="panel" aria-labelledby="d-lock">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">The ledger</p>
                    <h2 id="d-lock">Lock line</h2>
                </div>
            </div>
            <p class="lock-line">{{ Icon::svg('lock') }}<span>The books are closed through <time datetime="2026-12-31">December 31, 2026</time>. Nothing dated on or before it changes.</span></p>
            <p class="lock-line">{{ Icon::svg('lock') }}<span>Nothing is closed yet. You close the books at a month end.</span></p>
        </section>

        {{-- Report controls and the amount table --}}
        <section class="panel" aria-labelledby="d-amounts">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">The ledger</p>
                    <h2 id="d-amounts">Report controls and amount table</h2>
                </div>
            </div>
            <form class="report-controls" action="#d-amounts">
                <div class="field">
                    <label for="d-as-of">As of</label>
                    <input id="d-as-of" type="date" value="2026-12-31">
                </div>
                <button type="button" class="button secondary">Show</button>
                <a class="button secondary push" href="#d-amounts">{{ Icon::svg('download') }}CSV</a>
            </form>
            <div class="table-wrap">
                <table class="amount-table rtable">
                    <caption class="visually-hidden">Sample trial balance</caption>
                    <thead>
                        <tr>
                            <th scope="col">Account</th>
                            <th scope="col" class="num">Debit</th>
                            <th scope="col" class="num">Credit</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr class="group-row"><th scope="colgroup" colspan="3">Assets</th></tr>
                        <tr>
                            <td class="lead"><span class="code">1010</span>Checking</td>
                            <td class="num" data-label="Debit">12,480.55</td>
                            <td class="num" data-label="Credit"></td>
                        </tr>
                        <tr>
                            <td class="lead"><span class="code">1200</span>Accounts receivable</td>
                            <td class="num" data-label="Debit">2,150.00</td>
                            <td class="num" data-label="Credit"></td>
                        </tr>
                        <tr class="group-row"><th scope="colgroup" colspan="3">Equity</th></tr>
                        <tr class="worked-out">
                            <td class="lead"><span class="code">3800</span>Retained earnings</td>
                            <td class="num" data-label="Debit"></td>
                            <td class="num" data-label="Credit">4,630.55</td>
                        </tr>
                        <tr>
                            <td class="lead"><span class="code">3900</span>Opening balance equity</td>
                            <td class="num" data-label="Debit"></td>
                            <td class="num" data-label="Credit">10,000.00</td>
                        </tr>
                    </tbody>
                    <tfoot>
                        <tr>
                            <th scope="row">Total</th>
                            <td class="num" data-label="Debit">14,630.55</td>
                            <td class="num" data-label="Credit">14,630.55</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            <p class="sign-rule">A line marked "worked out" is not an account's own balance: the books work it out.</p>
        </section>

        {{-- Statement --}}
        <section class="panel" aria-labelledby="d-statement">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">The ledger</p>
                    <h2 id="d-statement">Statement</h2>
                </div>
            </div>
            <div class="statement">
                <div class="statement-head">
                    <p class="business">Sample business</p>
                    <p class="title">Balance sheet</p>
                    <p class="when">As of <time datetime="2026-12-31">December 31, 2026</time></p>
                </div>
                <table>
                    <caption class="visually-hidden">Sample balance sheet</caption>
                    <thead>
                        <tr><th scope="col"><span class="visually-hidden">Account</span></th><th scope="col" class="num">Amount</th></tr>
                    </thead>
                    <tbody>
                        <tr class="st-section"><th scope="rowgroup" colspan="2">Assets</th></tr>
                        <tr class="st-group"><th scope="rowgroup" colspan="2">Current assets</th></tr>
                        <tr class="st-line"><th scope="row">1010 Checking</th><td class="num">12,480.55</td></tr>
                        <tr class="st-line"><th scope="row">1200 Accounts receivable</th><td class="num">2,150.00</td></tr>
                        <tr class="st-sub"><th scope="row">Total current assets</th><td class="num">14,630.55</td></tr>
                        <tr class="st-total"><th scope="row">Total assets</th><td class="num">14,630.55</td></tr>
                    </tbody>
                    <tbody>
                        <tr class="st-section"><th scope="rowgroup" colspan="2">Equity</th></tr>
                        <tr class="st-line flat"><th scope="row">3900 Opening balance equity</th><td class="num">10,000.00</td></tr>
                        <tr class="st-line flat"><th scope="row">Net income this year <span class="st-note">worked out</span></th><td class="num">4,630.55</td></tr>
                        <tr class="st-total st-grand"><th scope="row">Total equity</th><td class="num">14,630.55</td></tr>
                    </tbody>
                </table>
                <p class="equation">{{ Icon::svg('check') }}<span>Assets <strong>14,630.55</strong> equal liabilities and equity <strong>14,630.55</strong>.</span></p>
            </div>
        </section>

        {{-- Entry form: header, lines, balance bar --}}
        <section class="panel" aria-labelledby="d-entry">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">The ledger</p>
                    <h2 id="d-entry">Entry form</h2>
                </div>
            </div>
            <div class="stack">
                <div class="notice danger error-summary" role="alert">
                    <strong>This entry wasn't posted.</strong>
                    <ul>
                        <li><a href="#d-l2-credit">The lines don't balance: debits are $25.00 and credits $24.00, a difference of $1.00.</a></li>
                    </ul>
                </div>
                <div class="entry-head">
                    <div class="field">
                        <label for="d-entry-date">Date</label>
                        <input id="d-entry-date" type="date" value="2026-11-15">
                    </div>
                    <div class="field">
                        <label for="d-entry-memo">Memo</label>
                        <textarea id="d-entry-memo">Office supplies for November</textarea>
                    </div>
                </div>
                <div class="table-wrap">
                    <table class="entry-lines">
                        <caption class="visually-hidden">The entry's lines</caption>
                        <thead>
                            <tr>
                                <th scope="col"><span class="visually-hidden">Line</span></th>
                                <th scope="col">Account</th>
                                <th scope="col">Debit</th>
                                <th scope="col">Credit</th>
                                <th scope="col">Contact</th>
                                <th scope="col">Line memo</th>
                                <th scope="col"><span class="visually-hidden">Remove</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td class="line-no"><span aria-hidden="true">1</span><span class="visually-hidden">Line 1</span></td>
                                <td class="c-account"><label class="cell-label" for="d-l1-account">Account<span class="visually-hidden">, line 1</span></label><select id="d-l1-account"><option>6050 Office supplies</option><option>1010 Checking</option></select></td>
                                <td class="c-amount"><label class="cell-label" for="d-l1-debit">Debit<span class="visually-hidden">, line 1</span></label><input class="amount-in" id="d-l1-debit" inputmode="decimal" value="25.00"></td>
                                <td class="c-amount"><label class="cell-label" for="d-l1-credit">Credit<span class="visually-hidden">, line 1</span></label><input class="amount-in" id="d-l1-credit" inputmode="decimal" value=""></td>
                                <td class="c-contact"><label class="cell-label" for="d-l1-contact">Contact<span class="visually-hidden">, line 1</span></label><select id="d-l1-contact"><option>No contact</option><option>Sample vendor</option></select></td>
                                <td class="c-memo"><label class="cell-label" for="d-l1-memo">Line memo<span class="visually-hidden">, line 1</span></label><input id="d-l1-memo" value="Paper and toner"></td>
                                <td class="c-remove"><button type="button" class="remove-line">{{ Icon::svg('remove') }}<span class="visually-hidden">Remove line 1</span></button></td>
                            </tr>
                            <tr class="bad">
                                <td class="line-no"><span aria-hidden="true">2</span><span class="visually-hidden">Line 2</span></td>
                                <td class="c-account"><label class="cell-label" for="d-l2-account">Account<span class="visually-hidden">, line 2</span></label><select id="d-l2-account"><option>1010 Checking</option><option>6050 Office supplies</option></select></td>
                                <td class="c-amount"><label class="cell-label" for="d-l2-debit">Debit<span class="visually-hidden">, line 2</span></label><input class="amount-in" id="d-l2-debit" inputmode="decimal" value=""></td>
                                <td class="c-amount"><label class="cell-label" for="d-l2-credit">Credit<span class="visually-hidden">, line 2</span></label><input class="amount-in" id="d-l2-credit" inputmode="decimal" value="24.00" aria-invalid="true" aria-describedby="d-l2-error"><p class="cell-error error" id="d-l2-error">Debits and credits differ by $1.00.</p></td>
                                <td class="c-contact"><label class="cell-label" for="d-l2-contact">Contact<span class="visually-hidden">, line 2</span></label><select id="d-l2-contact"><option>No contact</option><option>Sample vendor</option></select></td>
                                <td class="c-memo"><label class="cell-label" for="d-l2-memo">Line memo<span class="visually-hidden">, line 2</span></label><input id="d-l2-memo" value=""></td>
                                <td class="c-remove"><button type="button" class="remove-line">{{ Icon::svg('remove') }}<span class="visually-hidden">Remove line 2</span></button></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="lines-actions">
                    <button type="button" class="button secondary small">{{ Icon::svg('plus') }}Add a line</button>
                </div>
                <div class="balance-bar off">
                    <dl>
                        <div class="fig"><dt>Debits</dt><dd>25.00</dd></div>
                        <div class="fig"><dt>Credits</dt><dd>24.00</dd></div>
                        <div class="fig"><dt>Difference</dt><dd>1.00</dd></div>
                    </dl>
                    <p class="state">{{ Icon::svg('alert') }}Out of balance by $1.00: debits are more than credits.</p>
                </div>
                <div class="balance-bar ok">
                    <dl>
                        <div class="fig"><dt>Debits</dt><dd>25.00</dd></div>
                        <div class="fig"><dt>Credits</dt><dd>25.00</dd></div>
                        <div class="fig"><dt>Difference</dt><dd>0.00</dd></div>
                    </dl>
                    <p class="state">{{ Icon::svg('check') }}Balanced: debits equal credits.</p>
                </div>
                <div class="balance-bar">
                    <dl>
                        <div class="fig"><dt>Debits</dt><dd>0.00</dd></div>
                        <div class="fig"><dt>Credits</dt><dd>0.00</dd></div>
                        <div class="fig"><dt>Difference</dt><dd>0.00</dd></div>
                    </dl>
                    <p class="state">No amounts yet.</p>
                </div>
            </div>
        </section>

        {{-- A posted entry: its facts --}}
        <section class="panel" aria-labelledby="d-facts">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">The ledger</p>
                    <h2 id="d-facts">Entry facts</h2>
                </div>
                <span class="chip ok">Posted</span>
            </div>
            <dl class="entry-facts">
                <div><dt>Entry</dt><dd><span class="entry-no">J-0042</span></dd></div>
                <div><dt>Date</dt><dd><time datetime="2026-11-15">November 15, 2026</time></dd></div>
                <div><dt>Posted by</dt><dd>Sample owner</dd></div>
                <div><dt>Amount</dt><dd class="amount">25.00</dd></div>
            </dl>
            <p class="final-line">{{ Icon::svg('info') }}Posted entries are final. A mistake is put right with a reversal.</p>
        </section>

        {{-- Checklist --}}
        <section class="panel" aria-labelledby="d-checklist">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">The ledger</p>
                    <h2 id="d-checklist">Checklist</h2>
                </div>
            </div>
            <ul class="checklist">
                <li class="pass"><span class="mark">{{ Icon::svg('check') }}<span class="visually-hidden">Passes:</span></span><span class="what">Every entry balances</span><span class="found">All 42 entries balance.</span></li>
                <li class="fail"><span class="mark">{{ Icon::svg('cross') }}<span class="visually-hidden">Does not pass:</span></span><span class="what">No drafts dated in the year</span><span class="found">1 draft is dated December 31, 2026. Post it or discard it, then close.</span></li>
            </ul>
        </section>

        {{-- Fields that cannot change, and a field's message --}}
        <section class="panel" aria-labelledby="d-readonly">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">The ledger</p>
                    <h2 id="d-readonly">Read-only value and field error</h2>
                </div>
            </div>
            <div class="form-grid">
                <div class="field">
                    <span class="field-label">Type</span>
                    <span class="readonly-value">Asset</span>
                    <p class="help">The type is fixed once the account has lines.</p>
                </div>
                <div class="field">
                    <label for="d-code">Code</label>
                    <input id="d-code" value="6050" aria-invalid="true" aria-describedby="d-code-error">
                    <p class="field-error error" id="d-code-error">Code 6050 is already 6050 Office supplies. Each code is used once.</p>
                </div>
            </div>
        </section>

        {{-- First steps, choice cards, stat cards with words, figure rows --}}
        <section class="panel" aria-labelledby="d-steps">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">The ledger</p>
                    <h2 id="d-steps">Steps list and choice cards</h2>
                </div>
            </div>
            <div class="stack">
                <ol class="steps-list">
                    <li><span class="step-text"><strong>Enter your opening balances</strong><span>Every balance you bring from before goes into one entry.</span></span><a class="button primary" href="#d-steps">Opening balances</a></li>
                    <li><span class="step-text"><strong>Add your customers and vendors</strong><span>A line on receivables or payables names one.</span></span><a class="button secondary" href="#d-steps">Contacts</a></li>
                </ol>
                <div class="choice-cards">
                    <div class="choice-card">
                        <h3>Type the balances</h3>
                        <p>One line for each account that has a balance on the first day.</p>
                        <a class="button secondary" href="#d-steps">Type them</a>
                    </div>
                    <div class="choice-card">
                        <h3>Bring them from a CSV file</h3>
                        <p>A file with an account and an amount on each row.</p>
                        <a class="button secondary" href="#d-steps">Choose a file</a>
                    </div>
                </div>
            </div>
        </section>

        <section aria-labelledby="d-words">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">The ledger</p>
                    <h2 id="d-words">Stat cards with words, and figure rows</h2>
                </div>
            </div>
            <div class="stack">
                <div class="stat-strip" role="list">
                    <div role="listitem"><p>{{ Icon::svg('journal', 'stat-icon') }}Entries</p><strong class="word">None yet</strong><span class="stat-note">Nothing is posted until you choose Post</span></div>
                    <div role="listitem"><p>{{ Icon::svg('accounts', 'stat-icon') }}Chart of accounts</p><strong>40</strong><span class="stat-note">accounts, ready to use</span></div>
                    <div role="listitem"><p>{{ Icon::svg('lock', 'stat-icon') }}Closed through</p><strong class="word">Nothing closed yet</strong><span class="stat-note">You close the books at a month end</span></div>
                </div>
                <div class="panel">
                    <dl class="figure-rows">
                        <div><dt>Sample customer</dt><dd>1,250.00</dd></div>
                        <div><dt>Another customer</dt><dd>900.00</dd></div>
                        <div class="total-fig"><dt>Receivables</dt><dd>2,150.00</dd></div>
                    </dl>
                    <p class="card-foot help">Figure rows: the label at the left, the figure at the right.</p>
                </div>
            </div>
        </section>

        {{-- Phone tables --}}
        <section class="panel" aria-labelledby="d-rtable">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">The ledger</p>
                    <h2 id="d-rtable">Phone tables</h2>
                </div>
            </div>
            <div class="stack">
                <p class="help">Up to 900 px each row becomes a small labelled block. The first table names its main amount (<code>main-amount</code> on the cell), which then stands at the top right beside the row's name. The second is the dense kind, for long lists such as the general ledger.</p>
                <div class="table-wrap">
                    <table class="rtable">
                        <caption class="visually-hidden">Sample journal</caption>
                        <thead>
                            <tr><th scope="col">Entry</th><th scope="col">Date</th><th scope="col">Memo</th><th scope="col" class="hide-phone">Posted by</th><th scope="col" class="num">Amount</th></tr>
                        </thead>
                        <tbody>
                            <tr><td class="lead"><a class="entry-no" href="#d-rtable">J-0042</a></td><td data-label="Date">Nov 15, 2026</td><td data-label="Memo">Office supplies for November</td><td class="hide-phone" data-label="Posted by">Sample owner</td><td class="num main-amount" data-label="Amount">25.00</td></tr>
                            <tr><td class="lead"><a class="entry-no" href="#d-rtable">J-0043</a></td><td data-label="Date">Nov 18, 2026</td><td data-label="Memo">Payment from a customer</td><td class="hide-phone" data-label="Posted by">Sample owner</td><td class="num main-amount" data-label="Amount">1,250.00</td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="table-wrap">
                    <table class="rtable dense">
                        <caption class="visually-hidden">Sample general ledger</caption>
                        <thead>
                            <tr><th scope="col">Date</th><th scope="col">Entry</th><th scope="col" class="num">Debit</th><th scope="col" class="num">Credit</th><th scope="col" class="num">Balance</th></tr>
                        </thead>
                        <tbody>
                            <tr><td class="lead">Nov 15, 2026</td><td data-label="Entry">J-0042</td><td class="num" data-label="Debit"></td><td class="num" data-label="Credit">25.00</td><td class="num" data-label="Balance">12,455.55</td></tr>
                            <tr><td class="lead">Nov 18, 2026</td><td data-label="Entry">J-0043</td><td class="num" data-label="Debit">1,250.00</td><td class="num" data-label="Credit"></td><td class="num" data-label="Balance">13,705.55</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>

        {{-- CSV --}}
        <section class="panel" aria-labelledby="d-csv">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">The ledger</p>
                    <h2 id="d-csv">CSV sample and preview</h2>
                </div>
            </div>
            <div class="stack">
                <pre class="csv-sample">account,debit,credit,contact
1010,12480.55,,
1200,2150.00,,Sample customer</pre>
                <div class="table-wrap">
                    <table class="csv-preview rtable">
                        <caption class="visually-hidden">The file's rows</caption>
                        <thead>
                            <tr><th scope="col">Row</th><th scope="col">Account</th><th scope="col" class="num">Debit</th><th scope="col">Contact</th></tr>
                        </thead>
                        <tbody>
                            <tr><td class="lead row-no">Row 2</td><td data-label="Account">1010 Checking</td><td class="num" data-label="Debit">12,480.55</td><td data-label="Contact"></td></tr>
                            <tr class="bad-row"><td class="lead row-no">Row 3</td><td data-label="Account">1200 Accounts receivable</td><td class="num" data-label="Debit">2,150.00</td><td class="full" data-label="Contact"><span class="field-error">A line on 1200 Accounts receivable needs a contact.</span></td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>

        {{-- Tokens --}}
        <section class="panel" aria-labelledby="d-tokens">
            <div class="panel-heading">
                <div>
                    <p class="eyebrow">Reference</p>
                    <h2 id="d-tokens">Color tokens</h2>
                </div>
            </div>
            <div class="token-grid">
                @foreach (['surface', 'paper', 'line', 'ink', 'muted', 'heading', 'accent', 'accent-ink', 'accent-soft', 'sidebar', 'sidebar-ink', 'sidebar-muted', 'sidebar-active', 'success', 'warning', 'danger', 'accent-100', 'accent-200', 'accent-300', 'accent-400', 'accent-500', 'accent-600', 'accent-700', 'accent-800', 'accent-900', 'focus', 'sidebar-accent', 'sidebar-warning', 'sidebar-danger'] as $token)
                    <div class="token token-{{ $token }}">
                        <i aria-hidden="true"></i>
                        <code>--{{ $token }}</code>
                    </div>
                @endforeach
            </div>
        </section>
    </div>
@endsection
