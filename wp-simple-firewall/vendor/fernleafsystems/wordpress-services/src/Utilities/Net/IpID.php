<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Services\Utilities\Net;

use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\Options\Transient;

class IpID {

	public const UNKNOWN = 'unknown';
	public const LOOPBACK = 'loopback';
	public const VISITOR = 'visitor';
	public const THIS_SERVER = 'server';

	/**
	 * How long a verified crawler IP is trusted before it's verified again (2 weeks).
	 */
	private const CRAWLER_IP_LIFETIME = 1209600;

	/**
	 * @var string
	 */
	private $ip;

	/**
	 * @var string|null
	 */
	private $agent;

	private $ignoreUserAgentInChecks = false;

	private $verifyDNS = true;

	public function __construct( string $ip, $agent = null ) {
		$this->ip = $ip;
		$this->agent = $agent;
	}

	public function setIgnoreUserAgent( bool $ignore = true ) :self {
		$this->ignoreUserAgentInChecks = $ignore;
		return $this;
	}

	/**
	 * Identifies the IP address and returns its identity key at index 0 and display name at index 1.
	 *
	 * @return array{0:string,1:string}
	 * @throws \Exception
	 */
	public function run() :array {
		$identity = $this->identify();
		if ( $identity[ 0 ] === self::UNKNOWN && Services::IP()->IpIn( $this->ip, [ Services::Request()->ip() ] ) ) {
			$identity = [ self::VISITOR, 'You' ];
		}
		return $identity;
	}

	/**
	 * Request detection already knows the visitor IP. Only standalone lookups need the "You" label.
	 */
	public static function RequestIdentity( string $ip ) :string {
		try {
			return ( new self( $ip, Services::Request()->getUserAgent() ) )->identify()[ 0 ];
		}
		catch ( \Exception $e ) {
			return self::UNKNOWN;
		}
	}

	/**
	 * @return array{0:string,1:string}
	 * @throws \Exception
	 */
	private function identify() :array {
		$srvIP = Services::IP();
		if ( !$srvIP->isValidIp( $this->ip ) ) {
			throw new \Exception( "A valid IP address was not provided." );
		}

		if ( $srvIP->isTrueLoopback( $this->ip ) ) {
			return [ self::LOOPBACK, 'Loopback' ];
		}

		if ( !$srvIP->isPrivateIP( $this->ip ) ) {
			if ( $srvIP->IpIn( $this->ip, $srvIP->getServerPublicIPs() ) ) {
				return [ self::THIS_SERVER, 'This Server' ];
			}

			$providers = Services::ServiceProviders()->getProviders();
			if ( empty( $providers ) ) {
				throw new \Exception( 'Could not request Provider IPs' );
			}

			// A fixed crawler range takes precedence over an overlapping service range.
			foreach ( [ 'crawlers', 'services' ] as $type ) {
				foreach ( $providers[ $type ] as $slug => $provider ) {
					if ( self::IsIpInProviderCollection( $this->ip, $provider ) ) {
						return [ $slug, $provider[ 'name' ] ];
					}
				}
			}

			foreach ( $providers[ 'crawlers' ] as $slug => $crawler ) {
				if ( $this->checkCrawler( $slug, $crawler ) ) {
					return [ $slug, $crawler[ 'name' ] ];
				}
			}
		}

		return [ self::UNKNOWN, 'Unknown' ];
	}

	public static function IsIpInProviderCollection( string $ip, array $collection ) :bool {
		$isOfService = false;

		if ( !empty( $collection[ 'ips' ] ) ) {
			$srvIP = Services::IP();
			$version = $srvIP->getIpVersion( $ip );
			if ( !empty( $version ) ) {
				$ips = $collection[ 'ips' ][ $version ] ?? [];
				try {
					$isOfService = $srvIP->IpIn( $ip, \is_array( $ips ) ? $ips : [] );
				}
				catch ( \Exception $e ) {
				}
			}
		}
		return $isOfService;
	}

	public static function IsIpInServiceCollection( string $ip, string $service ) :bool {
		$isOfService = false;
		$bots = Services::ServiceProviders()->getProviders();
		if ( !empty( $bots ) && !empty( $bots[ 'services' ] ) && !empty( $bots[ 'services' ][ $service ] ) ) {
			$isOfService = self::IsIpInProviderCollection( $ip, $bots[ 'services' ][ $service ] );
		}
		return $isOfService;
	}

	/**
	 * @since 2.26 - we use a single transient to store all crawler IPs and we keep each IP for 2 weeks.
	 */
	private function checkCrawler( string $crawlerSlug, array $crawlerSpec ) :bool {
		$now = Services::Request()->ts();

		$crawlerIPs = Transient::Get( 'apto_crawlerips' );
		if ( !\is_array( $crawlerIPs ) ) {
			$crawlerIPs = [];
		}
		if ( empty( $crawlerIPs[ $crawlerSlug ] ) ) {
			$crawlerIPs[ $crawlerSlug ] = [];
		}

		$updateIpStorage = false;
		$hostnameRegex = $crawlerSpec[ 'host_pattern' ] ?? null;
		// A verified IP is trusted until it expires, and is then verified again like an unknown IP.
		$verifiedAt = $crawlerIPs[ $crawlerSlug ][ $this->ip ] ?? null;
		$isVerified = $verifiedAt !== null && $now - $verifiedAt < self::CRAWLER_IP_LIFETIME;
		if ( !$isVerified && $this->verifyDNS && $this->hasValidHostPattern( $hostnameRegex )
			 && ( $this->ignoreUserAgentInChecks || $this->verifyAgent( $crawlerSpec ) ) ) {
			// Only verify IP if the UserAgent is provided.
			if ( ( new VerifyHostToIP( $this->ip, $crawlerSlug, $hostnameRegex ) )->run() ) {
				$updateIpStorage = true;
				$crawlerIPs[ $crawlerSlug ][ $this->ip ] = $now;
				$isVerified = true;
			}
		}

		if ( $updateIpStorage ) {
			// First clean all crawlers of stale IPs.
			foreach ( \array_keys( $crawlerIPs ) as $slug ) {
				$crawlerIPs[ $slug ] = \array_filter(
					$crawlerIPs[ $slug ],
					fn( int $ts ) => ( $now - $ts ) < self::CRAWLER_IP_LIFETIME
				);
			}
			Transient::Set( 'apto_crawlerips', $crawlerIPs, defined( '\MONTH_IN_SECONDS' ) ? \MONTH_IN_SECONDS : \WEEK_IN_SECONDS*4 );
		}

		return $isVerified;
	}

	private function hasValidHostPattern( $hostnameRegex ) :bool {
		return \is_string( $hostnameRegex )
			   && $hostnameRegex !== ''
			   && @\preg_match( $hostnameRegex, '' ) !== false;
	}

	public function setVerifyDNS( bool $verify = true ) :self {
		$this->verifyDNS = $verify;
		return $this;
	}

	private function verifyAgent( array $data ) :bool {
		$agentValid = false;

		if ( empty( $data[ 'agents' ] ) ) {
			$agentValid = true; // since we can't verify agents where there are none to test.
		}
		elseif ( !empty( $this->agent ) ) {
			foreach ( $data[ 'agents' ] as $agent ) {
				if ( \stripos( $this->agent, $agent ) !== false ) {
					$agentValid = true;
					break;
				}
			}
		}

		return $agentValid;
	}
}
