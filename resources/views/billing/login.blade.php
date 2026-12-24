@extends('billing.layout')
@section('title', 'Sign in')
@section('content')
<section class="signin">
<h1>Sign in to billing</h1>
<form method="post" action="/login">
    @csrf
    <label>Email <input name="email" type="email" required autocomplete="username" value="{{ old('email') }}"></label>
    <label>Password <input name="password" type="password" required autocomplete="current-password"></label>
    <button>Sign in</button>
</form>
@if(app()->isLocal() && in_array(request()->ip(), ['127.0.0.1','::1']))
<details><summary>Local demo accounts</summary>
<p>Customer: steady@alpha.test<br>Merchant: merchant@alpha.test<br>Password: BillingDemo!2026</p>
</details>
@endif
</section>
@endsection
