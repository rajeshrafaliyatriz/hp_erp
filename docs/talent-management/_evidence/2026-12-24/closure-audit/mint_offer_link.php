<?php
/*
 * LOCAL CLONE ONLY (refuses anything else): issues the candidate's one-time offer link for ONE offer through the app's own OfferLinkService, WITHOUT the e-mail path of
 * POST /talent-offers/{id}/candidate-link (that route may try to send a message; this does not). The token is written to a file and never printed.
 *   php mint_offer_link.php <offer-id> <token-file>
 */
chdir('C:/Users/MILAN/Downloads/hp_erp');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\talent\TalentOffer;
use Illuminate\Support\Facades\DB;

if (config('database.connections.mysql.host') !== '127.0.0.1' || (string) config('database.connections.mysql.port') !== '3307') {
    fwrite(STDERR, "REFUSED: not the local clone\n");
    exit(2);
}

$offerId = (int) ($argv[1] ?? 0);
$file = $argv[2] ?? '';
$offer = TalentOffer::find($offerId);
if (!$offer || $file === '') {
    fwrite(STDERR, "usage: php mint_offer_link.php <offer-id> <token-file>\n");
    exit(2);
}

$tenant = (int) $offer->sub_institute_id;
$email = DB::table('talent_job_applications')->where('id', $offer->application_id)->value('email');
$minted = app(App\Services\Talent\OfferLinkService::class)->mint($offer, $tenant, '2025', null, $email);
file_put_contents($file, $minted['token']);
echo "token for offer {$offerId} written to the file (not printed); expires {$minted['expires_at']->toDateTimeString()}\n";
