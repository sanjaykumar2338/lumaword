@extends('legal-layout')
@section('title', 'Support')
@section('description', 'Find help with LUMA accounts, billing, privacy, and account deletion.')
@section('heading', 'Support')
@section('content')
<section><h2>Get help</h2><p>If you can sign in, use <a href="/feedback">Beta feedback</a> to contact the LUMA team about the app. You can manage your membership in <a href="{{ route('settings') }}">Account settings</a> and read the <a href="{{ route('account-deletion') }}">account deletion instructions</a>.</p><p>The official public support email and business address are pending owner confirmation. Until those are provided, users unable to sign in do not have a public contact channel. This must be resolved before production publication and store or Google verification submission.</p></section>
@endsection
