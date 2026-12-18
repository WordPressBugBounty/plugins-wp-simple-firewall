<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Services\Utilities\Net;

use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\Integrations\AptoWebApi\Api;

class VerifyHostToIP {

	private string $ip;

	private string $crawler;

	private string $hostnameRegex;

	public function __construct( string $ip, string $crawler, string $hostnameRegex ) {
		$this->ip = $ip;
		$this->crawler = $crawler;
		$this->hostnameRegex = $hostnameRegex;
	}

	public function run() :bool {
		$srvIP = Services::IP();
		$version = (int)$srvIP->getIpVersion( $this->ip );
		if ( DNS::MissingVerificationFunctions( $version ) !== [] ) {
			return false;
		}

		$isVerifiedCrawlerBot = false;

		// 1. Can we resolve the IP to a hostname
		$hostname = DNS::Reverse( $this->ip );
		if ( !empty( $hostname ) ) {

			if ( $hostname !== $this->ip ) {
				// 2. The hostname is the crawler's, and 3. it resolves back to this IP. The lookup is in the IP's own
				// version, because an IPv6 crawler's hostname may have no IPv4 address. Anyone can point their own
				// IP's reverse DNS at a crawler's hostname, so only the hostname's own addresses verify it.
				$isVerifiedCrawlerBot = \preg_match( $this->hostnameRegex, $hostname )
										&& $srvIP->IpIn( $this->ip, DNS::ForwardAll( $hostname, $version ) );
			}
			// rDNS failed, and is IPv6
			elseif ( $version === 6 ) {
				if ( $this->crawler === 'facebook' ) {
					$result = ( new Api() )->geoIP( $this->ip );
					if ( \str_contains( \strtolower( $result[ 'asn' ][ 'organization' ] ?? '' ), 'facebook' ) ) {
						$isVerifiedCrawlerBot = true;
					}
				}
			}
		}

		return $isVerifiedCrawlerBot;
	}
}