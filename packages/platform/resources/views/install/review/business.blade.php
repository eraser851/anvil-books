{{--
    The review page's row for the business or household (OrganizationStep).
      answers  name, address (or null)
--}}
@use('Anvil\Core\Product')
<tr>
                        <th scope="row">{{ Product::capitalized('organization') }}</th>
                        <td>
                            {{ $answers['name'] }}
                            <br><span class="muted">{{ $answers['address'] ?? 'No address given' }}</span>
                        </td>
                    </tr>
