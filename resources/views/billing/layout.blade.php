<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>@yield('title') · Meter</title>
<style>
*{box-sizing:border-box}
:root{font:15px/1.55 system-ui,sans-serif;color:#192e37;background:#f3f6f6;--teal:#086558;--muted:#506873;--line:#d7e1e2}
body,h1,h2,h3,p{margin:0}
header{background:#122f35;color:white}
header>div,main{width:min(1120px,94%);margin:auto}
header>div,.row{display:flex;align-items:center;gap:14px;justify-content:space-between;flex-wrap:wrap}
header>div{padding:15px 0}
header a{color:white;text-decoration:none;font-size:22px;font-weight:730;letter-spacing:-.7px}
header form{margin:0}
header nav{display:flex;gap:18px;margin-right:auto;margin-left:14px}
header nav a{font-size:15px;font-weight:600;letter-spacing:0;padding:4px 0;border-bottom:2px solid transparent}
header nav a[aria-current]{border-color:white}
header button{border:1px solid #789796;background:none;color:white;padding:6px 12px}
main{padding:28px 0 60px}
h1{font-size:clamp(24px,4vw,32px);letter-spacing:-.9px}
h2{font-size:19px;letter-spacing:-.3px;margin-bottom:10px}
h3{font-size:16px;margin:12px 0 5px}
small,.muted,dt{color:var(--muted);font-size:13px}
a,summary{color:var(--teal);font-weight:600;cursor:pointer}
section,article{background:white;border:1px solid var(--line);border-radius:12px;padding:21px;margin-top:18px;min-width:0}
svg [hidden]{display:none}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:18px;align-items:start}
.grid>div{min-width:0}
strong.amount{display:block;font-size:29px;letter-spacing:-1px;font-variant-numeric:tabular-nums}
button,input,select{border-radius:7px;font:inherit;padding:9px 12px}
input,select{max-width:100%;border:1px solid #a8babc;background:white;color:#18333b}
input[type=checkbox]{accent-color:var(--teal);width:16px;height:16px;vertical-align:middle}
button{background:var(--teal);border:1px solid var(--teal);color:white;cursor:pointer;font-weight:600}
button:hover{filter:brightness(1.12)}
button.secondary{color:#30444e;background:white;border-color:#bac9cb}
form{margin-top:12px}
label{display:block;margin:8px 0}
label input:not([type=checkbox]),.wide{display:block;width:100%;margin-top:5px}
.track{background:#ecf2f2;overflow:hidden;border-radius:6px;height:10px;margin:13px 0 6px}
.track span{display:block;height:100%;background:var(--teal)}
.scroll{overflow-x:auto}
table{width:100%;border-collapse:collapse;font-size:14px;font-variant-numeric:tabular-nums}
th,td{text-align:left;padding:11px 10px;border-bottom:1px solid #e6eded;vertical-align:top}
th{font-size:12px;color:var(--muted);font-weight:600;background:#f7f9f9}
td:last-child,th:last-child{text-align:right}
.notice,.warning,.error{margin:12px 0;padding:12px 16px;border-radius:7px;background:#dbf4ec;color:#10544b;overflow-wrap:anywhere}
.warning{background:#fff1d2;color:#754606}
.error{background:#ffe8e4;color:#942519}
details{margin-top:12px}
.pill{display:inline-block;background:#e1f2eb;color:#195847;border-radius:20px;padding:3px 10px;font-size:13px}
.signin{max-width:430px;margin:7vh auto;padding:30px}
.signin button{margin-top:12px;width:100%}
.break{overflow-wrap:anywhere}
@media(max-width:760px){.grid{display:block}section,article{padding:14px}header>div,.row{gap:8px}th,td{padding:8px}table{white-space:nowrap}.break{white-space:normal}}
@media print{header,.no-print,details,.notice{display:none}:root{background:white;font-size:12px}main{width:100%;padding:0}section{border:0;padding:0}th,td{padding:6px}}
</style>
</head>
<body>
<header><div>
<a href="/portal">Meter · Billing</a>
@auth
@if(auth()->user()->customer_id === null)
<nav aria-label="Main"><a href="/portal/dashboard" @if(request()->is('portal/dashboard')) aria-current="page" @endif>Dashboard</a><a href="/portal" @if(request()->is('portal')) aria-current="page" @endif>Customers</a></nav>
@endif
<span>{{ auth()->user()->email }}</span>
<form method="post" action="/logout">@csrf<button>Sign out</button></form>
@endauth
</div></header>
<main>
@if(session('notice'))<p role="status" class="notice">{{ session('notice') }}</p>@endif
@if($errors->any())<p class="error" role="alert">{{ $errors->first() }}</p>@endif
@yield('content')
</main>
</body>
</html>
