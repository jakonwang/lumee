@extends('emails.layout')

@section('lang', str_replace('_', '-', app()->getLocale()))

@section('preheader'){{ __('We answered your question about :product.', ['product' => $product->title]) }}@endsection

@section('content')
    <h1 style="margin:0 0 16px;font-family:{{ $c['serif'] }};font-size:28px;font-weight:normal;">{{ __('Your question was answered') }}</h1>
    <p style="margin:0 0 20px;">{{ __('Thanks for asking about :product. Here is our answer:', ['product' => $product->title]) }}</p>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border:1px solid {{ $c['border'] }};border-radius:12px;">
        <tr><td style="padding:16px 18px;font-size:15px;line-height:1.6;">
            <div style="color:{{ $c['muted'] }};font-size:13px;margin-bottom:6px;">{{ __('Your question') }}</div>
            <div style="margin-bottom:14px;white-space:pre-line;">{{ $q->question }}</div>
            <div style="color:{{ $c['muted'] }};font-size:13px;margin-bottom:6px;">{{ __('Our answer') }}</div>
            <div style="white-space:pre-line;">{{ $q->answer }}</div>
        </td></tr>
    </table>
    @include('emails.partials.button', ['href' => $url, 'label' => __('View the product')])
@endsection

@section('footer')
    {{ __('You received this email because you asked a question about a product at :store.', ['store' => $store->name]) }}<br>
    <a href="{{ $store->storefrontUrl() }}" style="color:{{ $c['muted'] }};">{{ $store->name }}</a>
@endsection
