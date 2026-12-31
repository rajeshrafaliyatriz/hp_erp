<?php

namespace App\Support\Agents;

/** Greetings and other everyday lines, answered at once and in correct Gujarati, which the small model does poorly. */
final class SmallTalk
{
    /** "Who are you", "what can you do": the caller answers, as it depends on the login. */
    public static function asksWho(string $message): bool
    {
        return self::is($message, '(who are you|what can you do|help|help me|tu (kon|koun) (che|chhe)|tame (kon|koun) cho|(tu|tame) (shu|su) (kari shake|kari shako|kare|karo)( (che|chhe|cho|chho))?|તું કોણ છે|તમે કોણ છો|તું શું કરી શકે( છે)?|તમે શું કરી શકો( છો)?|મદદ)');
    }

    /** Null when the message is a real question. Patterns cover the whole message, so "hi, how do I ..." is not caught. */
    public static function reply(string $message, bool $gu): ?string
    {
        return match (true) {
            self::is($message, '(hi|hii+|hello|hey|namaste|namaskar|kem cho|kem chho|good (morning|afternoon|evening)|jai shree krishna|નમસ્તે|કેમ છો|હેલો|नमस्ते)( (sir|madam|bhai|there))?') => $gu
                ? 'નમસ્તે! હું Agent છું. તમને શું જાણવું છે?' : 'Hello! I am Agent. What would you like to know?',
            self::is($message, '(thank you|thanks|thank u|thx|aabhar|dhanyavad|આભાર|ધન્યવાદ|धन्यवाद)( (so much|very much|bhai|sir))?') => $gu
                ? 'આપનું સ્વાગત છે! બીજું કંઈ પૂછવું હોય તો પૂછો.' : 'You are welcome. Ask me anything else.',
            self::is($message, '(ok|okay|done|saru|barabar|bye|good bye|સારું|બરાબર|ઓકે)') => $gu ? 'બરાબર. જરૂર પડે ત્યારે પૂછજો.' : 'Alright. Ask whenever you need.',
            preg_match('/password|પાસવર્ડ|पासवर्ड/iu', $message) === 1 && mb_strlen($message) < 120 => $gu
                ? 'પાસવર્ડ ભૂલી ગયા હો તો G2G ના login page પર "Forgot password?" દબાવો. બીજા કોઈનો પાસવર્ડ બદલવો હોય તો તમારા Admin ને કહો.'
                : 'If you have forgotten your password, press "Forgot password?" on the G2G sign-in page. To change someone else\'s, ask your Admin.',
            default => null,
        };
    }

    private static function is(string $message, string $pattern): bool
    {
        return preg_match('/^(?:'.$pattern.')$/u', trim((string) preg_replace('/[\s!?.,]+/u', ' ', mb_strtolower($message)))) === 1;
    }
}
