<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Services\Utilities\Net;

use FernleafSystems\Wordpress\Services\Services;

class DNS {

	private static array $Forward = [];

	/**
	 * @var array<int,array<string,string[]>>
	 */
	private static array $ForwardAll = [];

	private static array $Reverse = [];

	/**
	 * PHP functions the host needs to enable for forward-confirmed reverse DNS.
	 * @return string[]
	 */
	public static function MissingVerificationFunctions( int $version ) :array {
		$missing = [];
		if ( !\function_exists( 'gethostbyaddr' ) ) {
			$missing[] = 'gethostbyaddr';
		}
		if ( $version === 6 ) {
			if ( !\function_exists( 'dns_get_record' ) ) {
				$missing[] = 'dns_get_record';
			}
		}
		elseif ( !\function_exists( 'gethostbynamel' ) && !\function_exists( 'gethostbyname' ) ) {
			$missing[] = 'gethostbynamel';
		}
		return $missing;
	}

	public static function Forward( string $hostname ) :string {
		if ( !isset( self::$Forward[ $hostname ] ) ) {
			self::$Forward[ $hostname ] = \function_exists( 'gethostbyname' ) ? @\gethostbyname( $hostname ) : $hostname; // returns hostname on failure
		}
		return self::$Forward[ $hostname ];
	}

	/**
	 * Every address the hostname resolves to in one IP version: its A records for 4, its AAAA records for 6.
	 * @return string[]
	 */
	public static function ForwardAll( string $hostname, int $version ) :array {
		if ( !isset( self::$ForwardAll[ $version ][ $hostname ] ) ) {
			if ( $version === 6 ) {
				$records = \function_exists( '\dns_get_record' ) ? @\dns_get_record( $hostname, \DNS_AAAA ) : false;
				$IPs = \is_array( $records ) ? \array_column( $records, 'ipv6' ) : [];
			}
			elseif ( \function_exists( 'gethostbynamel' ) ) {
				$IPs = @\gethostbynamel( $hostname );
			}
			else {
				$address = self::Forward( $hostname );
				$IPs = $address === $hostname ? [] : [ $address ];
			}
			self::$ForwardAll[ $version ][ $hostname ] = \is_array( $IPs ) ? $IPs : [];
		}
		return self::$ForwardAll[ $version ][ $hostname ];
	}

	public static function Reverse( string $ip ) :string {
		if ( !isset( self::$Reverse[ $ip ] ) ) {
			self::$Reverse[ $ip ] = \function_exists( 'gethostbyaddr' ) ? (string)@\gethostbyaddr( $ip ) : ''; // returns the ip or false on failure
		}
		return self::$Reverse[ $ip ];
	}

	public static function Resolves( string $ipHost ) :bool {
		$ipHost = \trim( $ipHost );
		if ( !empty( $ipHost ) ) {
			$resolved = Services::IP()->isValidIp( $ipHost ) ? self::Reverse( $ipHost ) : self::Forward( $ipHost );
			$resolves = !empty( $resolved ) && $resolved !== $ipHost;
		}
		else {
			$resolves = false;
		}
		return $resolves;
	}
}