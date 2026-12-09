<?php

namespace App\Currency\Domain\ValueObject;

use App\Currency\Domain\Exception\ExchangeRateProviderValidationError;
use App\Currency\Domain\Exception\InvalidExchangeRateProviderException;

final readonly class ExchangeRateProvider
{
    /**
     * Frankfurter v2 /providers snapshot checked on 2026-12-09; these providers cover
     * at least one currency in CurrencyCode::supportedCodes(). Refresh when either catalog changes.
     *
     * @var array<non-empty-string, non-empty-string>
     */
    private const array SUPPORTED = [
        'amcm' => 'Autoridade Monetária de Macau',
        'bam' => 'Bank Al-Maghrib',
        'banrep' => 'Banco de la República',
        'banxico' => 'Banco de México',
        'bb' => 'Bangladesh Bank',
        'bbk' => 'Deutsche Bundesbank',
        'bcb' => 'Banco Central do Brasil',
        'bcbo' => 'Banco Central de Bolivia',
        'bcc' => 'Banco Central de Cuba',
        'bcccd' => 'Banque Centrale du Congo',
        'bcch' => 'Banco Central de Chile',
        'bccr' => 'Banco Central de Costa Rica',
        'bceao' => 'Banque Centrale des Etats de l\'Afrique de l\'Ouest',
        'bcp' => 'Banco Central del Paraguay',
        'bcra' => 'Banco Central de la República Argentina',
        'bct' => 'Banque Centrale de Tunisie',
        'bcu' => 'Banco Central del Uruguay',
        'bcv' => 'Banco Central de Venezuela',
        'bdi' => 'Banca d\'Italia',
        'bdl' => 'Banque du Liban',
        'bdp' => 'Banco de Portugal',
        'bfm' => 'Banky Foiben\'i Madagasikara',
        'bi' => 'Bank Indonesia',
        'bis' => 'Bank for International Settlements',
        'bm' => 'Banco de Mocambique',
        'bna' => 'Banco Nacional de Angola',
        'bnm' => 'Bank Negara Malaysia',
        'bnr' => 'Banca Națională a României',
        'bnrrw' => 'Banque Nationale du Rwanda',
        'boa' => 'Bank of Algeria',
        'bob' => 'Bank of Botswana',
        'boc' => 'Bank of Canada',
        'boe' => 'Bank of England',
        'bog' => 'Bank of Ghana',
        'boi' => 'Bank of Israel',
        'boj' => 'Bank of Japan',
        'boja' => 'Bank of Jamaica',
        'bom' => 'Bank of Mongolia',
        'bomu' => 'Bank of Mauritius',
        'bot' => 'Bank of Thailand',
        'bota' => 'Bank of Tanzania',
        'boz' => 'Bank of Zambia',
        'brb' => 'Banque de la Republique du Burundi',
        'bsp' => 'Bangko Sentral ng Pilipinas',
        'cba' => 'Central Bank of Armenia',
        'cbar' => 'Central Bank of the Republic of Azerbaijan',
        'cbbh' => 'Central Bank of Bosnia and Herzegovina',
        'cbc' => 'Central Bank of the Republic of China (Taiwan)',
        'cbe' => 'Central Bank of Egypt',
        'cbg' => 'Central Bank of The Gambia',
        'cbi' => 'Central Bank of Iraq',
        'cbic' => 'Central Board of Indirect Taxes and Customs',
        'cbk' => 'Central Bank of Kenya',
        'cbkkw' => 'Central Bank of Kuwait',
        'cbllr' => 'Central Bank of Liberia',
        'cbm' => 'Central Bank of Myanmar',
        'cbn' => 'Central Bank of Nigeria',
        'cbo' => 'Central Bank of Oman',
        'cbr' => 'Central Bank of Russia',
        'cbs' => 'Central Bank of Samoa',
        'cbsl' => 'Central Bank of Sri Lanka',
        'cbssc' => 'Central Bank of Seychelles',
        'cbtt' => 'Central Bank of Trinidad and Tobago',
        'cbu' => 'Central Bank of Uzbekistan',
        'cbvs' => 'Centrale Bank van Suriname',
        'cfets' => 'China Foreign Exchange Trade System',
        'cm' => 'Coin Metrics',
        'cnb' => 'Czech National Bank',
        'dab' => 'Da Afghanistan Bank',
        'dnb' => 'Danmarks Nationalbank',
        'ecb' => 'European Central Bank',
        'estv' => 'Swiss Federal Tax Administration',
        'fbil' => 'Financial Benchmarks India',
        'fred' => 'Federal Reserve Bank of St. Louis',
        'hkma' => 'Hong Kong Monetary Authority',
        'hmrc' => 'HM Revenue & Customs',
        'hnb' => 'Hrvatska Narodna Banka',
        'imf' => 'International Monetary Fund',
        'inforeuro' => 'European Commission',
        'jpc' => 'Japan Customs',
        'lb' => 'Lietuvos Bankas',
        'mas' => 'Monetary Authority of Singapore',
        'mma' => 'Maldives Monetary Authority',
        'mnb' => 'Magyar Nemzeti Bank',
        'nb' => 'Norges Bank',
        'nbc' => 'National Bank of Cambodia',
        'nbe' => 'National Bank of Ethiopia',
        'nbg' => 'National Bank of Georgia',
        'nbk' => 'National Bank of Kazakhstan',
        'nbkr' => 'National Bank of the Kyrgyz Republic',
        'nbm' => 'National Bank of Moldova',
        'nbp' => 'Narodowy Bank Polski',
        'nbrb' => 'Natsyyanalny Bank Respubliki Belarus',
        'nbrm' => 'Narodna Banka na Republika Severna Makedonija',
        'nbs' => 'Narodna banka Srbije',
        'nbt' => 'National Bank of Tajikistan',
        'nbu' => 'Natsionalnyi Bank Ukrainy',
        'nrb' => 'Nepal Rastra Bank',
        'nrbt' => 'National Reserve Bank of Tonga',
        'pma' => 'Palestine Monetary Authority',
        'rb' => 'Sveriges Riksbank',
        'rba' => 'Reserve Bank of Australia',
        'rbf' => 'Reserve Bank of Fiji',
        'rbm' => 'Reserve Bank of Malawi',
        'rbv' => 'Reserve Bank of Vanuatu',
        'sama' => 'Saudi Central Bank',
        'sarb' => 'South African Reserve Bank',
        'sbi' => 'Seðlabanki Íslands',
        'sbp' => 'State Bank of Pakistan',
        'tcmb' => 'Türkiye Cumhuriyet Merkez Bankası',
        'ust' => 'U.S. Department of the Treasury',
    ];

    private function __construct(
        public string $id,
        public string $name,
    ) {}

    public static function fromString(string $id): self
    {
        return self::tryFromString($id)
            ?? throw new InvalidExchangeRateProviderException(ExchangeRateProviderValidationError::UNSUPPORTED_PROVIDER);
    }

    public static function tryFromString(string $id): ?self
    {
        $normalized = strtolower(trim($id));
        $name = self::SUPPORTED[$normalized] ?? null;

        return $name === null ? null : new self($normalized, $name);
    }

    /** @return list<self> */
    public static function all(): array
    {
        $providers = [];
        foreach (self::SUPPORTED as $id => $name) {
            $providers[] = new self($id, $name);
        }

        return $providers;
    }
}
