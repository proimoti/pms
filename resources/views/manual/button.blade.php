{{-- Бутон „Ръчна операция“ от картата (05.12.2026): само за администратора; едната страна е попълнена. --}}
@if (auth()->user()->is_company_admin)
    <div class="actions" style="margin-top: 18px;">
        <a class="button secondary" style="margin-top: 0;" href="{{ '/manual-operations/create?debit[account]='.$account.'&debit['.$field.']='.$id }}">{{ __('manual.screen.button') }}</a>
    </div>
@endif
