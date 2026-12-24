<fieldset>
    <legend>Waive charges (optional)</legend>
    @if ($quote['upgrade_eligible_paise'] > 0)
        <label><input type="checkbox" name="waive_upgrade" value="1"> Waive the higher base price for the rest of this cycle (up to {{ $money($quote['upgrade_eligible_paise']) }})</label>
    @endif
    <label><input type="checkbox" name="waive_overage" value="1"> Waive extra usage charges on the current plan</label>
    <label><input type="checkbox" name="waive_new_overage" value="1"> Waive extra usage charges on the new plan, this cycle only</label>
    <label>Reason (needed if you waive anything)<input name="reason" maxlength="500"></label>
</fieldset>
