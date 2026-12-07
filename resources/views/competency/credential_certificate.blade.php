{{-- Printable certificate for a VERIFIED credential on the competency register (PL4c).

    The look and the page geometry are the Learning module's standard certificate (resources/views/lms/certificate.blade.php), copied so that view stays untouched:
    A4 landscape (297mm x 210mm), the same concentric frame, the same type, the same seal. Only the words differ: this page says the holder HOLDS a credential and that the
    organisation has VERIFIED it. It never says the organisation issued the credential, and it carries no verification code or public link.

    Variables: $organisation ['name','logo'], $holder, $credential [name, type, issuing_body, credential_id, valid_from, valid_until, is_expired, competency],
    $verified_on, $verified_by, $issued_on, $size [title, holder, issuer, id: font sizes in pt that step down with the length]. Every optional piece may be null.

    The comment closes flush before the doctype so no whitespace lands ahead of the %PDF header. --}}<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>{{ $credential['name'] }}</title>
<style>
    @page {
        size: 297mm 210mm landscape;
        margin: 8mm 10mm;
    }
    * {
        box-sizing: border-box;
    }
    html, body {
        margin: 0 !important;
        padding: 0 !important;
        font-family: 'DejaVu Serif', 'Times-Roman', Georgia, serif;
        color: #0f172a;
        background: #ffffff;
    }

    .frame-outer {
        position: fixed;
        top: 0;
        left: 0;
        right: 0;
        bottom: 0;
        border: 4px double #1e3a8a;
    }
    .frame-gold {
        position: fixed;
        top: 2.2mm;
        left: 2.2mm;
        right: 2.2mm;
        bottom: 2.2mm;
        border: 1.5px solid #c59b27;
    }
    .frame-inner {
        position: fixed;
        top: 4.4mm;
        left: 4.4mm;
        right: 4.4mm;
        bottom: 4.4mm;
        border: 1.5px solid #0c1e3c;
    }

    .footer-bar {
        position: fixed;
        bottom: 6mm;
        left: 7mm;
        right: 7mm;
        border-top: 1px solid #e2e8f0;
        padding-top: 2.5mm;
    }
    .meta-label {
        font-family: 'DejaVu Sans', sans-serif;
        text-transform: uppercase;
        letter-spacing: 0.8px;
        font-size: 6.5pt;
        color: #94a3b8;
        font-weight: bold;
    }
    .meta-value {
        font-family: 'DejaVu Sans', sans-serif;
        font-weight: bold;
        color: #0f172a;
        font-size: 8pt;
    }
    .expired-badge {
        color: #dc2626;
        font-weight: bold;
    }

    .cert-content {
        padding: 10mm 14mm 0;
        text-align: center;
    }
    .issuer-logo {
        max-height: 38px;
        max-width: 160px;
        display: block;
        margin: 0 auto 1.5mm;
    }
    .issuer-title {
        font-family: 'DejaVu Sans', sans-serif;
        font-size: 10.5pt;
        letter-spacing: 3.5px;
        text-transform: uppercase;
        color: #b8860b;
        font-weight: bold;
    }
    .eyebrow {
        font-family: 'DejaVu Sans', sans-serif;
        font-size: 9pt;
        letter-spacing: 4px;
        text-transform: uppercase;
        color: #1e3a8a;
        font-weight: bold;
        margin: 3.5mm 0 1.5mm;
    }
    .rule-gold {
        display: inline-block;
        width: 38mm;
        height: 1px;
        background: #c59b27;
        vertical-align: middle;
        margin: 0 3mm;
    }
    .cert-title {
        font-size: 25pt;
        font-weight: bold;
        color: #0f172a;
        margin: 1.5mm 0 2mm;
        letter-spacing: 0.5px;
    }
    .awarded-to {
        font-style: italic;
        font-size: 11.5pt;
        color: #64748b;
        margin: 2mm 0;
    }
    .learner-name {
        font-size: 30pt;
        font-weight: bold;
        color: #0c1e3c;
        display: inline-block;
        border-bottom: 2.5px solid #c59b27;
        padding: 0 20mm 2mm;
        margin-bottom: 3.5mm;
    }
    .citation {
        font-size: 11pt;
        color: #475569;
        line-height: 1.45;
        max-width: 225mm;
        margin: 0 auto;
    }
    .course-name {
        font-size: 17pt;
        font-weight: bold;
        color: #1e3a8a;
        margin: 2mm 0 1mm;
    }
    .course-desc {
        font-size: 9pt;
        color: #64748b;
        font-style: italic;
        margin-bottom: 3mm;
    }
    .tag-chip {
        display: inline-block;
        background: #f1f5f9;
        border: 1px solid #cbd5e1;
        color: #1e3a8a;
        font-family: 'DejaVu Sans', sans-serif;
        font-size: 7.5pt;
        font-weight: 600;
        padding: 0.8mm 3.2mm;
        margin: 0 1.5mm;
        border-radius: 2mm;
    }

    .endorsement-table {
        width: 100%;
        margin-top: 17mm;
    }
    .sig-line {
        width: 54mm;
        border-bottom: 1.2px solid #94a3b8;
        margin: 0 auto 2mm;
    }
    .sig-name {
        font-family: 'DejaVu Serif', cursive, serif;
        font-size: 12.5pt;
        font-style: italic;
        color: #1e3a8a;
        margin-bottom: 1mm;
    }
    .sig-role {
        font-family: 'DejaVu Sans', sans-serif;
        font-size: 7.5pt;
        text-transform: uppercase;
        letter-spacing: 1px;
        color: #475569;
        font-weight: bold;
    }
    .sig-org {
        font-family: 'DejaVu Sans', sans-serif;
        font-size: 6.5pt;
        color: #94a3b8;
    }
    .seal-badge {
        width: 62px;
        height: 62px;
        margin: 0 auto;
        border: 2.5px solid #c59b27;
        border-radius: 50%;
        background: #fefce8;
        text-align: center;
        padding-top: 5px;
    }
    .seal-text {
        font-family: 'DejaVu Sans', sans-serif;
        font-size: 4.6pt;
        font-weight: bold;
        letter-spacing: 0.3px;
        color: #854d0e;
        text-transform: uppercase;
        line-height: 1.1;
        margin-top: 2px;
    }
</style>
</head>
<body>

<div class="frame-outer"></div>
<div class="frame-gold"></div>
<div class="frame-inner"></div>

<div class="cert-content">
    @if (!empty($organisation['logo']))
        <img class="issuer-logo" src="{{ $organisation['logo'] }}" alt="Logo">
    @endif
    @if (!empty($organisation['name']))
        <div class="issuer-title">{{ $organisation['name'] }}</div>
    @endif

    <div class="eyebrow">
        <span class="rule-gold"></span>
        Certificate of Verified Credential
        <span class="rule-gold"></span>
    </div>

    <div class="cert-title" style="font-size: {{ $size['title'] }}pt;">{{ $credential['name'] }}</div>

    <div class="awarded-to">This is to certify that</div>

    <div>
        <span class="learner-name" style="font-size: {{ $size['holder'] }}pt;">{{ $holder }}</span>
    </div>

    <div class="citation">
        holds this credential{{ !empty($credential['issuing_body']) ? ', issued by' : '' }}
        @if (!empty($credential['issuing_body']))
            <div class="course-name" style="font-size: {{ $size['issuer'] }}pt;">{{ $credential['issuing_body'] }}</div>
        @endif
        @if (!empty($organisation['name']))
            <div class="course-desc">and that {{ $organisation['name'] }} has verified it.</div>
        @else
            <div class="course-desc">and that it has been verified.</div>
        @endif
    </div>

    @if (!empty($credential['type']) || !empty($credential['competency']))
        <div>
            @if (!empty($credential['type']))
                <span class="tag-chip">{{ $credential['type'] }}</span>
            @endif
            @if (!empty($credential['competency']))
                <span class="tag-chip">Supports: {{ $credential['competency'] }}</span>
            @endif
        </div>
    @endif

    <table class="endorsement-table" cellpadding="0" cellspacing="0">
        <tr>
            <td width="35%" align="center" valign="bottom">
                @php($signer = $verified_by ?: ($organisation['name'] ?? null))
                <div class="sig-name">{{ $signer ?: 'Human Resources' }}</div>
                <div class="sig-line"></div>
                <div class="sig-role">Verified by</div>
                <div class="sig-org">
                    {{ trim(($signer ? 'Human Resources' : '') . (($signer && !empty($verified_on)) ? ', ' : '') . ($verified_on ?? '')) }}
                </div>
            </td>
            <td width="30%" align="center" valign="middle">
                <div class="seal-badge">
                    <img src="data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHdpZHRoPSIyNCIgaGVpZ2h0PSIyNCIgdmlld0JveD0iMCAwIDI0IDI0IiBmaWxsPSIjYjg4NjBiIj48cG9seWdvbiBwb2ludHM9IjEyLDIgMTUsOSAyMiw5IDE3LDE0IDE5LDIxIDEyLDE3IDUsMjEgNywxNCAyLDkgOSw5Ii8+PC9zdmc+" width="18" height="18" style="display:block; margin: 0 auto;">
                    <div class="seal-text">VERIFIED<br>CREDENTIAL</div>
                </div>
            </td>
            <td width="35%" align="center" valign="bottom">
                <div class="sig-name">{{ $issued_on }}</div>
                <div class="sig-line"></div>
                <div class="sig-role">Date of issue</div>
                <div class="sig-org">Credential register</div>
            </td>
        </tr>
    </table>
</div>

<div class="footer-bar">
    <table width="100%" cellpadding="0" cellspacing="0" style="table-layout: fixed;">
        <tr>
            <td width="28%" align="left">
                <div class="meta-label">Credential ID</div>
                <div class="meta-value" style="font-size: {{ $size['id'] }}pt; word-wrap: break-word;">{{ !empty($credential['credential_id']) ? $credential['credential_id'] : 'Not recorded' }}</div>
            </td>
            <td width="24%" align="center">
                <div class="meta-label">Valid from</div>
                <div class="meta-value">{{ !empty($credential['valid_from']) ? $credential['valid_from'] : 'Not recorded' }}</div>
            </td>
            <td width="24%" align="center">
                <div class="meta-label">Valid until</div>
                <div class="meta-value {{ $credential['is_expired'] ? 'expired-badge' : '' }}">
                    {{ !empty($credential['valid_until'])
                        ? $credential['valid_until'] . ($credential['is_expired'] ? ' (Expired)' : '')
                        : 'Does not expire' }}
                </div>
            </td>
            <td width="24%" align="right">
                <div class="meta-label">Verified on</div>
                <div class="meta-value">{{ !empty($verified_on) ? $verified_on : 'Not recorded' }}</div>
            </td>
        </tr>
    </table>
</div>

</body>
</html>
