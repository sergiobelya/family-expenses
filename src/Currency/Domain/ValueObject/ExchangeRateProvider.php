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
        'AMCM' => 'Autoridade Monetária de Macau',
        'BAM' => 'Bank Al-Maghrib',
        'BANREP' => 'Banco de la República',
        'BANXICO' => 'Banco de México',
        'BB' => 'Bangladesh Bank',
        'BBK' => 'Deutsche Bundesbank',
        'BCB' => 'Banco Central do Brasil',
        'BCBO' => 'Banco Central de Bolivia',
        'BCC' => 'Banco Central de Cuba',
        'BCCCD' => 'Banque Centrale du Congo',
        'BCCH' => 'Banco Central de Chile',
        'BCCR' => 'Banco Central de Costa Rica',
        'BCEAO' => 'Banque Centrale des Etats de l\'Afrique de l\'Ouest',
        'BCP' => 'Banco Central del Paraguay',
        'BCRA' => 'Banco Central de la República Argentina',
        'BCT' => 'Banque Centrale de Tunisie',
        'BCU' => 'Banco Central del Uruguay',
        'BCV' => 'Banco Central de Venezuela',
        'BDI' => 'Banca d\'Italia',
        'BDL' => 'Banque du Liban',
        'BDP' => 'Banco de Portugal',
        'BFM' => 'Banky Foiben\'i Madagasikara',
        'BI' => 'Bank Indonesia',
        'BIS' => 'Bank for International Settlements',
        'BM' => 'Banco de Mocambique',
        'BNA' => 'Banco Nacional de Angola',
        'BNM' => 'Bank Negara Malaysia',
        'BNR' => 'Banca Națională a României',
        'BNRRW' => 'Banque Nationale du Rwanda',
        'BOA' => 'Bank of Algeria',
        'BOB' => 'Bank of Botswana',
        'BOC' => 'Bank of Canada',
        'BOE' => 'Bank of England',
        'BOG' => 'Bank of Ghana',
        'BOI' => 'Bank of Israel',
        'BOJ' => 'Bank of Japan',
        'BOJA' => 'Bank of Jamaica',
        'BOM' => 'Bank of Mongolia',
        'BOMU' => 'Bank of Mauritius',
        'BOT' => 'Bank of Thailand',
        'BOTA' => 'Bank of Tanzania',
        'BOZ' => 'Bank of Zambia',
        'BRB' => 'Banque de la Republique du Burundi',
        'BSP' => 'Bangko Sentral ng Pilipinas',
        'CBA' => 'Central Bank of Armenia',
        'CBAR' => 'Central Bank of the Republic of Azerbaijan',
        'CBBH' => 'Central Bank of Bosnia and Herzegovina',
        'CBC' => 'Central Bank of the Republic of China (Taiwan)',
        'CBE' => 'Central Bank of Egypt',
        'CBG' => 'Central Bank of The Gambia',
        'CBI' => 'Central Bank of Iraq',
        'CBIC' => 'Central Board of Indirect Taxes and Customs',
        'CBK' => 'Central Bank of Kenya',
        'CBKKW' => 'Central Bank of Kuwait',
        'CBLLR' => 'Central Bank of Liberia',
        'CBM' => 'Central Bank of Myanmar',
        'CBN' => 'Central Bank of Nigeria',
        'CBO' => 'Central Bank of Oman',
        'CBR' => 'Central Bank of Russia',
        'CBS' => 'Central Bank of Samoa',
        'CBSL' => 'Central Bank of Sri Lanka',
        'CBSSC' => 'Central Bank of Seychelles',
        'CBTT' => 'Central Bank of Trinidad and Tobago',
        'CBU' => 'Central Bank of Uzbekistan',
        'CBVS' => 'Centrale Bank van Suriname',
        'CFETS' => 'China Foreign Exchange Trade System',
        'CM' => 'Coin Metrics',
        'CNB' => 'Czech National Bank',
        'DAB' => 'Da Afghanistan Bank',
        'DNB' => 'Danmarks Nationalbank',
        'ECB' => 'European Central Bank',
        'ESTV' => 'Swiss Federal Tax Administration',
        'FBIL' => 'Financial Benchmarks India',
        'FRED' => 'Federal Reserve Bank of St. Louis',
        'HKMA' => 'Hong Kong Monetary Authority',
        'HMRC' => 'HM Revenue & Customs',
        'HNB' => 'Hrvatska Narodna Banka',
        'IMF' => 'International Monetary Fund',
        'INFOREURO' => 'European Commission',
        'JPC' => 'Japan Customs',
        'LB' => 'Lietuvos Bankas',
        'MAS' => 'Monetary Authority of Singapore',
        'MMA' => 'Maldives Monetary Authority',
        'MNB' => 'Magyar Nemzeti Bank',
        'NB' => 'Norges Bank',
        'NBC' => 'National Bank of Cambodia',
        'NBE' => 'National Bank of Ethiopia',
        'NBG' => 'National Bank of Georgia',
        'NBK' => 'National Bank of Kazakhstan',
        'NBKR' => 'National Bank of the Kyrgyz Republic',
        'NBM' => 'National Bank of Moldova',
        'NBP' => 'Narodowy Bank Polski',
        'NBRB' => 'Natsyyanalny Bank Respubliki Belarus',
        'NBRM' => 'Narodna Banka na Republika Severna Makedonija',
        'NBS' => 'Narodna banka Srbije',
        'NBT' => 'National Bank of Tajikistan',
        'NBU' => 'Natsionalnyi Bank Ukrainy',
        'NRB' => 'Nepal Rastra Bank',
        'NRBT' => 'National Reserve Bank of Tonga',
        'PMA' => 'Palestine Monetary Authority',
        'RB' => 'Sveriges Riksbank',
        'RBA' => 'Reserve Bank of Australia',
        'RBF' => 'Reserve Bank of Fiji',
        'RBM' => 'Reserve Bank of Malawi',
        'RBV' => 'Reserve Bank of Vanuatu',
        'SAMA' => 'Saudi Central Bank',
        'SARB' => 'South African Reserve Bank',
        'SBI' => 'Seðlabanki Íslands',
        'SBP' => 'State Bank of Pakistan',
        'TCMB' => 'Türkiye Cumhuriyet Merkez Bankası',
        'UST' => 'U.S. Department of the Treasury',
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
        $normalized = strtoupper(trim($id));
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
