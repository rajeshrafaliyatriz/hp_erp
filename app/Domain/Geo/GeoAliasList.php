<?php

namespace App\Domain\Geo;

/**
 * Other spellings people and web pages use for an Indian state or city, mapped to the name the dataset uses. Only renamings and spellings of the SAME place - never a
 * neighbouring place and never a name two places share (Aurangabad is in Bihar and Maharashtra, so it is deliberately NOT here). geo:import loads each row that points at a
 * state or city that really exists in the data and reports the ones that do not.
 *
 * states: alias => state code (the dataset's)      cities: alias => [dataset city name, state code]
 */
final class GeoAliasList
{
    public const STATES = [
        'orissa' => 'OR', 'uttaranchal' => 'UK', 'pondicherry' => 'PY', 'nct of delhi' => 'DL', 'national capital territory of delhi' => 'DL', 'new delhi' => 'DL',
        'delhi ncr' => 'DL', 'jammu and kashmir' => 'JK', 'j k' => 'JK', 'j and k' => 'JK', 'telengana' => 'TG', 'chattisgarh' => 'CT', 'chhatisgarh' => 'CT',
        'dadra and nagar haveli' => 'DH', 'daman and diu' => 'DH', 'dadra nagar haveli' => 'DH', 'andaman nicobar' => 'AN', 'andaman and nicobar' => 'AN',
        'tamilnadu' => 'TN', 'madhyapradesh' => 'MP', 'uttarpradesh' => 'UP', 'westbengal' => 'WB', 'himachal' => 'HP',
    ];

    public const CITIES = [
        'bangalore' => ['Bengaluru', 'KA'], 'bangalore urban' => ['Bengaluru', 'KA'], 'bengaluru urban' => ['Bengaluru', 'KA'], 'bombay' => ['Mumbai', 'MH'],
        'calcutta' => ['Kolkata', 'WB'], 'madras' => ['Chennai', 'TN'], 'gurgaon' => ['Gurugram', 'HR'], 'poona' => ['Pune', 'MH'], 'baroda' => ['Vadodara', 'GJ'],
        'cochin' => ['Kochi', 'KL'], 'trivandrum' => ['Thiruvananthapuram', 'KL'], 'allahabad' => ['Prayagraj', 'UP'], 'benares' => ['Varanasi', 'UP'],
        'banaras' => ['Varanasi', 'UP'], 'mysore' => ['Mysuru', 'KA'], 'pondicherry' => ['Puducherry', 'PY'], 'mangalore' => ['Mangaluru', 'KA'],
        'belgaum' => ['Belagavi', 'KA'], 'vizag' => ['Visakhapatnam', 'AP'], 'visakhapatnam city' => ['Visakhapatnam', 'AP'], 'trichy' => ['Tiruchirappalli', 'TN'],
        'tiruchirapalli' => ['Tiruchirappalli', 'TN'], 'ahmedabad city' => ['Ahmedabad', 'GJ'], 'new delhi' => ['Delhi', 'DL'], 'bhubaneshwar' => ['Bhubaneswar', 'OR'], 'cuttack city' => ['Cuttack', 'OR'], 'kolhapur city' => ['Kolhapur', 'MH'],
        'panjim' => ['Panaji', 'GA'], 'ganganagar' => ['Sri Ganganagar', 'RJ'],
        'tumkur' => ['Tumakuru', 'KA'], 'hubli' => ['Hubballi', 'KA'], 
        'bijapur' => ['Vijayapura', 'KA'], 'vijaywada' => ['Vijayawada', 'AP'],
        'jabalpur city' => ['Jabalpur', 'MP'], 'gwalior city' => ['Gwalior', 'MP'], 'nashik city' => ['Nashik', 'MH'], 
    ];
}
