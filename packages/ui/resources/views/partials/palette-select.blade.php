{{--
    The Theme list of the sidebar: the shipped themes, the person's Custom theme once
    it is saved, and Follow Omarchy where it is offered. The layout draws it twice,
    in the sidebar's footer and in the phone menu; the page script keeps every list
    marked data-palette-select in step.
      id             the list's id (its label points at it)
      omarchyOption  the Omarchy theme to offer (OmarchyLook), or null
--}}
@use('Anvil\Ui\OmarchyLook')
@use('Anvil\Ui\Palettes')
@use('Anvil\Ui\Http\Controllers\AppearanceController')
<select id="{{ $id }}" data-palette-select>
                    @foreach (Palettes::shipped() as $key)
                        <option value="{{ $key }}" @if (Palettes::isDarkOnly($key)) data-mode-locked="dark" @endif @selected($appearance->palette === $key)>{{ Palettes::label($key) }}</option>
                    @endforeach
                    @if ($appearance->hasSavedCustom())
                        <option value="{{ Palettes::CUSTOM }}"
                                data-href="{{ route('appearance.custom', ['v' => $appearance->customHash()]) }}"
                                @selected($appearance->palette === Palettes::CUSTOM && $appearance->customSource === 'own')>{{ Palettes::label(Palettes::CUSTOM) }}</option>
                    @elseif ($appearance->usesCustom())
                        <option value="{{ Palettes::CUSTOM }}"
                                data-href="{{ route('appearance.everyone', ['v' => $appearance->everyone->customHash()]) }}"
                                selected>{{ Palettes::label(Palettes::CUSTOM) }}</option>
                    @endif
                    @if ($omarchyOption instanceof OmarchyLook)
                        <option value="{{ Palettes::OMARCHY }}"
                                data-href="{{ AppearanceController::omarchyHref($omarchyOption) }}"
                                data-mode-locked="{{ $omarchyOption->mode() }}"
                                @selected($appearance->palette === Palettes::OMARCHY)>{{ Palettes::label(Palettes::OMARCHY) }}</option>
                    @endif
                </select>
