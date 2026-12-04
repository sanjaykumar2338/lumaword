@extends('legal-layout')
@section('title', 'Support')
@section('description', 'Find help with LUMA accounts, billing, privacy, and account deletion.')
@section('heading', 'Support')
@section('content')
<section><h2>Get help</h2><p>The proposed public contact is <a href="mailto:support@lumaword.app">support@lumaword.app</a>. Its ownership and ability to receive and answer requests must be confirmed before production publication. If you can sign in, you can also use <a href="/feedback">Beta feedback</a> to contact the LUMA team about the app. Manage your membership in <a href="{{ route('settings') }}">Account settings</a> and read the <a href="{{ route('account-deletion') }}">account deletion instructions</a>.</p><p>The business address is pending owner confirmation.</p></section>
@endsection
