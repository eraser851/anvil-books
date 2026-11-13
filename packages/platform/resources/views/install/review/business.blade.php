{{--
    The review page's rows for the business or household (OrganizationStep), and
    for the time zone the same step asked for.
      answers  name, address (or null), timezone (a zone's name, or none)
--}}
@use('Anvil\Core\Clock')
@use('Anvil\Core\Product')
@use('Anvil\Platform\Support\TimeZoneList')
<tr>
                        <th scope="row">{{ Product::capitalized('organization') }}</th>
                        <td>
                            {{ $answers['name'] }}
                            <br><span class="muted">{{ $answers['address'] ?? 'No address given' }}</span>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Time zone</th>
                        <td>{{ TimeZoneList::label(is_string($answers['timezone'] ?? null) && Clock::isZone($answers['timezone']) ? $answers['timezone'] : Clock::DEFAULT_ZONE) }}</td>
                    </tr>
