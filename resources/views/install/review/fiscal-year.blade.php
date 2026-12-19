{{--
    The review page's row for Books' fiscal-year step (App\Install\FiscalYearStep).
      answers  month
--}}
@use('App\Install\FiscalYearStep')
<tr>
                        <th scope="row">Fiscal year starts</th>
                        <td>{{ FiscalYearStep::MONTHS[$answers['month']] ?? '' }}</td>
                    </tr>
