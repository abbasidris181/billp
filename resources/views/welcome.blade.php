@extends('auth.layout')

@section('title', 'Log in')
@section('heading', 'Welcome back')
@section('subtitle', 'Log in to your '.config('app.name').' account.')

@section('content')
    @if (session('status'))
        <p class="portal-feedback" role="status">{{ session('status') }}</p>
    @endif
    <form method="POST" action="{{ route('login.store') }}" aria-labelledby="form-heading">
        @csrf
        <h2 id="form-heading" class="auth-form-heading">Log in with email or phone</h2>
        <div class="auth-fields">
            <x-auth.field use-placeholder name="identifier" label="Email address or phone number" autocomplete="username" maxlength="255" />
            <x-auth.field use-placeholder name="password" label="Password" type="password" autocomplete="current-password" />
        </div>
        <button class="auth-submit" type="submit">Log In</button>
    </form>
    <a class="auth-switch" href="{{ route('password.request') }}">Forgot password?</a>
    <hr class="auth-divider auth-switch-divider">
    <a class="auth-switch" href="{{ route('register') }}">Don’t have an account? Sign up</a>
@endsection
