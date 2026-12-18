<!DOCTYPE html>
<html lang="{{ $locale }}" dir="{{ $dir }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
</head>
{{-- Table layout and inline styles: mail clients strip <style> blocks and flexbox. --}}
<body style="margin:0;padding:0;background-color:#f4f5f7;font-family:'Helvetica Neue',Helvetica,Arial,sans-serif;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f4f5f7;padding:24px 12px;">
    <tr>
        <td align="center">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
                   style="max-width:560px;background-color:#ffffff;border-radius:16px;overflow:hidden;border:1px solid #e5e7eb;">
                <tr>
                    <td style="background-color:#4f46e5;padding:24px 28px;">
                        <span style="color:#ffffff;font-size:20px;font-weight:700;letter-spacing:-0.02em;">{{ config('platform.localization.brand.'.$locale, 'Talimi') }}</span>
                    </td>
                </tr>
                <tr>
                    <td style="padding:28px;" dir="{{ $dir }}" align="{{ $dir === 'rtl' ? 'right' : 'left' }}">
                        <p style="margin:0 0 6px;color:#6b7280;font-size:14px;">
                            {{ $user->name ? str_replace('{name}', $user->name, (string) config('platform.communication.email.greeting.'.$locale, 'Hi {name},')) : '' }}
                        </p>
                        <h1 style="margin:0 0 12px;color:#111827;font-size:20px;font-weight:700;line-height:1.35;">
                            {{ $title }}
                        </h1>

                        @if ($body)
                            <p style="margin:0 0 20px;color:#374151;font-size:15px;line-height:1.6;">{{ $body }}</p>
                        @endif

                        @if ($actionUrl)
                            <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:4px 0 8px;">
                                <tr>
                                    <td style="background-color:#4f46e5;border-radius:10px;">
                                        <a href="{{ $actionUrl }}"
                                           style="display:inline-block;padding:12px 22px;color:#ffffff;font-size:15px;font-weight:600;text-decoration:none;">
                                            {{ $actionLabel }}
                                        </a>
                                    </td>
                                </tr>
                            </table>
                            <p style="margin:12px 0 0;color:#9ca3af;font-size:12px;line-height:1.5;word-break:break-all;">
                                Or paste this into your browser:<br>{{ $actionUrl }}
                            </p>
                        @endif
                    </td>
                </tr>
                <tr>
                    <td style="border-top:1px solid #e5e7eb;padding:18px 28px;">
                        <p style="margin:0;color:#9ca3af;font-size:12px;line-height:1.6;">
                            {{ config('platform.communication.email.footer.'.$locale) }}
                            <a href="{{ rtrim(config('app.frontend_url'), '/') }}/profile/settings"
                               style="color:#4f46e5;text-decoration:none;">{{ $locale === 'ar' ? 'إعدادات الإشعارات' : ($locale === 'he' ? 'הגדרות התראות' : 'Notification settings') }}</a>
                        </p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
