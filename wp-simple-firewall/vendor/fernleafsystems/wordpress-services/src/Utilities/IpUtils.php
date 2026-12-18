<?php

namespace FernleafSystems\Wordpress\Services\Utilities;

use FernleafSystems\Wordpress\Services\Exceptions\NotAnIpAddressOrRangeException;
use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities;
use FernleafSystems\Wordpress\Services\Utilities\Integrations\Ipify;
use FernleafSystems\Wordpress\Services\Utilities\Net\FindSourceFromIp;
use IPLib\Factory;

class IpUtils {

	private Utilities\Net\VisitorIpDetection $ipDetector;

	/**
	 * @var string[]
	 */
	private ?array $myIPs = null;

	/**
	 * It's possible to give a range for $ip to test whether it is contained with the array or ips or ranges.
	 * @throws NotAnIpAddressOrRangeException
	 */
	public static function IpIn( string $ip, array $ipsOrRanges, bool $throwException = false ) :bool {
		$in = false;

		// Avoid parsing thousands of individual provider addresses as IPLib ranges.
		$needleBounds = self::PlainIpv4Bounds( $ip );
		$needle6 = $needleBounds === null && self::CanPackIpv6() ? self::PackedIpv6Address( $ip ) : null;
		$needsRangeParser = $needleBounds === null && $needle6 === null;
		$IP = $needsRangeParser ? Factory::parseRangeString( $ip ) : null;

		if ( $needsRangeParser && empty( $IP ) ) {
			if ( $throwException ) {
				throw new NotAnIpAddressOrRangeException( $ip );
			}
		}
		else {
			foreach ( $ipsOrRanges as $ipOrRangeHaystack ) {
				$hayBounds = $needleBounds !== null && \is_string( $ipOrRangeHaystack ) ? self::PlainIpv4Bounds( $ipOrRangeHaystack ) : null;
				if ( $hayBounds !== null ) {
					if ( $hayBounds[ 0 ] <= $needleBounds[ 0 ] && $needleBounds[ 1 ] <= $hayBounds[ 1 ] ) {
						$in = true;
						break;
					}
					continue;
				}

				$hay6 = $needle6 !== null && \is_string( $ipOrRangeHaystack ) ? self::PackedIpv6Address( $ipOrRangeHaystack ) : null;
				if ( $hay6 !== null ) {
					if ( $needle6 === $hay6 ) {
						return true;
					}
					continue;
				}

				// IPv6 subnets could also be optimised later. For now IPLib handles them.
				$IP ??= Factory::parseRangeString( $ip );
				$range = Factory::parseRangeString( $ipOrRangeHaystack );
				if ( empty( $range ) ) {
					if ( $throwException ) {
						throw new NotAnIpAddressOrRangeException( $ipOrRangeHaystack );
					}
				}
				elseif ( $range->containsRange( $IP ) ) {
					$in = true;
					break;
				}
			}
		}
		return $in;
	}

	private static function CanPackIpv6() :bool {
		return \function_exists( 'inet_pton' ) && \inet_pton( '::1' ) !== false;
	}

	private static function PackedIpv6Address( string $ip ) :?string {
		if ( !\filter_var( $ip, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6 ) ) {
			return null;
		}
		$packed = \inet_pton( $ip );
		return $packed === false ? null : $packed;
	}

	/**
	 * First and last address, as integers, of a plain IPv4 address ("a.b.c.d") or CIDR ("a.b.c.d/n").
	 * Null for anything else, including on 32-bit PHP where the addresses don't fit in an int.
	 * @return array{0:int,1:int}|null
	 */
	private static function PlainIpv4Bounds( string $ipOrRange ) :?array {
		if ( \PHP_INT_SIZE < 8
			 || !\preg_match( '#^(\d{1,3}(?:\.\d{1,3}){3})(?:/([0-9]|[12][0-9]|3[0-2]))?$#D', $ipOrRange, $parts )
			 || \filter_var( $parts[ 1 ], \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4 ) === false ) {
			return null;
		}
		$prefix = isset( $parts[ 2 ] ) ? (int)$parts[ 2 ] : 32;
		$mask = $prefix === 0 ? 0 : ( 0xFFFFFFFF << ( 32 - $prefix ) ) & 0xFFFFFFFF;
		$first = \ip2long( $parts[ 1 ] ) & $mask;
		return [ $first, $first | ( ~$mask & 0xFFFFFFFF ) ];
	}

	/**
	 * Checks if an IPv4 or IPv6 address is contained in the list of given IPs or subnets.
	 * @param string       $requestIp IP to check
	 * @param string|array $ips       List of IPs or subnets (can be a string if only a single one)
	 * @return bool Whether the IP is valid
	 * @deprecated
	 */
	public static function checkIp( $requestIp, $ips ) :bool {

		if ( \method_exists( '\FernleafSystems\Wordpress\Services\Utilities\IpUtils', 'IpIn' ) ) {
			try {
				$isIP = self::IpIn( (string)$requestIp, \is_array( $ips ) ? $ips : [ $ips ] );
			}
			catch ( \Exception $e ) {
				$isIP = false;
			}
		}
		else {
			$isIP = false;

			if ( !is_array( $ips ) ) {
				$ips = [ $ips ];
			}

			$method = substr_count( $requestIp, ':' ) > 1 ? 'checkIp6' : 'checkIp4';
			foreach ( $ips as $ip ) {
				try {
					if ( self::$method( $requestIp, $ip ) ) {
						$isIP = true;
						break;
					}
				}
				catch ( \Exception $e ) {
					$isIP = false;
				}
			}
		}

		return $isIP;
	}

	/**
	 * Compares two IPv4 addresses.
	 * In case a subnet is given, it checks if it contains the request IP.
	 * @param string $requestIp IPv4 address to check
	 * @param string $ip        IPv4 address or subnet in CIDR notation
	 * @return bool Whether the IP is valid
	 */
	public static function checkIp4( $requestIp, $ip ) :bool {
		$isIP = false;

		if ( filter_var( $requestIp, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4 ) ) {

			if ( false !== \strpos( $ip, '/' ) ) {
				[ $address, $netmask ] = \explode( '/', $ip, 2 );
			}
			else {
				$address = $ip;
				$netmask = 32;
			}

			$isIP = $netmask >= 0 && $netmask <= 32
					&& ( false !== ip2long( $address ) )
					&& filter_var( $address, \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV4 )
					&&
					0 === substr_compare(
						sprintf( '%032b', ip2long( $requestIp ) ),
						sprintf( '%032b', ip2long( $address ) ),
						0, $netmask
					);
		}
		return $isIP;
	}

	/**
	 * Compares two IPv6 addresses.
	 * In case a subnet is given, it checks if it contains the request IP.
	 * @param string $requestIp IPv6 address to check
	 * @param string $ip        IPv6 address or subnet in CIDR notation
	 * @return bool Whether the IP is valid
	 * @throws \Exception When IPV6 support is not enabled
	 * @author David Soria Parra <dsp at php dot net>
	 * @see    https://github.com/dsp/v6tools
	 */
	public static function checkIp6( $requestIp, $ip ) :bool {
		if ( !self::CanPackIpv6() ) {
			throw new \Exception( 'Native IPv6 address packing is unavailable.' );
		}

		if ( false !== \strpos( $ip, '/' ) ) {
			[ $address, $netmask ] = \explode( '/', $ip, 2 );

			if ( '0' === $netmask ) {
				return (bool)unpack( 'n*', @inet_pton( $address ) );
			}

			if ( $netmask < 1 || $netmask > 128 ) {
				return false;
			}
		}
		else {
			$address = $ip;
			$netmask = 128;
		}

		$bytesAddr = unpack( 'n*', inet_pton( $address ) );
		$bytesTest = unpack( 'n*', inet_pton( $requestIp ) );

		$is = false;
		if ( !empty( $bytesAddr ) && !empty( $bytesTest ) ) {
			$is = true;
			for ( $i = 1, $ceil = ceil( $netmask/16 ) ; $i <= $ceil ; ++$i ) {
				$left = $netmask - 16*( $i - 1 );
				$left = ( $left <= 16 ) ? $left : 16;
				$mask = ~( 0xffff >> $left ) & 0xffff;
				if ( ( $bytesAddr[ $i ] & $mask ) != ( $bytesTest[ $i ] & $mask ) ) {
					$is = false;
					break;
				}
			}
		}
		return $is;
	}

	public function version( string $ip ) :int {
		$IP = Factory::parseRangeString( $ip );
		if ( empty( $IP ) ) {
			throw new NotAnIpAddressOrRangeException( $ip );
		}
		return $IP->getAddressType();
	}

	/**
	 * @param string $ip
	 * @return bool|int
	 */
	public function getIpVersion( $ip ) {
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return 4;
		}
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return 6;
		}
		return false;
	}

	/**
	 * @param string $ip
	 * @return string
	 */
	public function getIpWhoisLookup( $ip ) {
		return sprintf( 'https://apps.db.ripe.net/db-web-ui/#/query?bflag&searchtext=%s#resultsSection', $ip );
	}

	/**
	 * @param string $ip
	 * @return string
	 */
	public function getIpInfo( $ip ) {
		return sprintf( 'https://redirect.li/map/?ip=%s', $ip );
	}

	/**
	 * @param string $ip
	 */
	public function getIpGeoInfo( $ip = null ) :string {
		return Services::HttpRequest()->getContent(
			sprintf( 'http://ip6.me/api/%s', empty( $ip ) ? '' : '/'.$ip )
		);
	}

	public function getIpDetector() :Utilities\Net\VisitorIpDetection {
		return $this->ipDetector ??= new Utilities\Net\VisitorIpDetection();
	}

	/**
	 * TODO: Switch this to use the Request::ip()
	 * @param bool $asHuman
	 * @return int|string|bool - visitor IP Address as IP2Long
	 * @deprecated 2.27
	 */
	public function getRequestIp( $asHuman = true ) {
		$ip = Services::Request()->ip();

		// If it's IPv6 we never return as long (we can't!)
		if ( !empty( $ip ) || $asHuman || $this->getIpVersion( $ip ) == 6 ) {
			return $ip;
		}

		return ip2long( $ip );
	}

	/**
	 * @param string $IP
	 */
	public function isPrivateIP( $IP ) :bool {
		return $this->isValidIp( $IP ) && !$this->isValidIp_PublicRemote( $IP );
	}

	/**
	 * @param string $IP
	 */
	public function isTrueLoopback( $IP ) :bool {
		$version = $this->getIpVersion( $IP );
		return ( $version === 4 && $this->checkIp4( $IP, '127.0.0.0/8' ) )
			   || ( $version === 6 && self::IpIn( $IP, [ '::1' ] ) );
	}

	public function isLoopback() :bool {
		return $this->IpIn( Services::Request()->ip(), $this->getServerPublicIPs() );
	}

	public function isSupportedIpv6() :bool {
		return self::CanPackIpv6();
	}

	/**
	 * @param string $ip
	 * @param bool   $flags
	 * @return bool
	 */
	public function isValidIp( $ip, $flags = null ) {
		return \filter_var( \trim( $ip ), \FILTER_VALIDATE_IP, empty( $flags ) ? 0 : $flags );
	}

	/**
	 * @param string $ip
	 */
	public function isValidIp4Range( $ip ) :bool {
		$range = false;
		if ( \strpos( $ip, '/' ) ) {
			[ $ip, $CIDR ] = \explode( '/', $ip );
			$range = $this->isValidIp( $ip ) && ( (int)$CIDR >= 0 && (int)$CIDR <= 32 );
		}
		return $range;
	}

	/**
	 * @param string $ip
	 */
	public function isValidIp6Range( $ip ) :bool {
		$isRange = false;
		if ( \strpos( $ip, '/' ) ) {
			[ $ip, $CIDR ] = \explode( '/', $ip );
			$isRange = $this->isValidIp( $ip ) && ( (int)$CIDR >= 0 && (int)$CIDR <= 128 );
		}
		return $isRange;
	}

	/**
	 * @param string $ip
	 */
	public function isValidIpOrRange( $ip ) :bool {
		return $this->isValidIp_PublicRemote( $ip ) || $this->isValidIpRange( $ip );
	}

	/**
	 * Assumes a valid IPv4 address is provided as we're only testing for a whether the IP is public or not.
	 * @param string $ip
	 * @return bool
	 */
	public function isValidIp_PublicRange( $ip ) {
		return $this->isValidIp( $ip, FILTER_FLAG_NO_PRIV_RANGE );
	}

	/**
	 * @param string $ip
	 * @return bool
	 */
	public function isValidIp_PublicRemote( $ip ) {
		return $this->isValidIp( $ip, ( FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) );
	}

	/**
	 * @param string $ip
	 * @return bool
	 */
	public function isValidIpRange( $ip ) :bool {
		return $this->isValidIp4Range( $ip ) || $this->isValidIp6Range( $ip );
	}

	/**
	 * @param bool $forceRefresh
	 * @return string[]
	 */
	public function getServerPublicIPs( $forceRefresh = false ) :array {
		if ( $forceRefresh || $this->myIPs === null ) {

			$IPs = Utilities\Options\Transient::Get( 'my_server_ips' );
			if ( empty( $IPs ) || !\is_array( $IPs ) || empty( $IPs[ 'check_at' ] ) ) {
				$IPs = [
					'check_at' => 0,
					'hash'     => '',
					'ips'      => []
				];
			}

			$age = Services::Request()->ts() - $IPs[ 'check_at' ];
			$isExpired = ( $age > HOUR_IN_SECONDS )
						 && ( Services::Data()->getServerHash() != $IPs[ 'hash' ] || $age > WEEK_IN_SECONDS );
			if ( $forceRefresh || $isExpired ) {
				$IPs = [
					'check_at' => Services::Request()->ts(),
					'hash'     => Services::Data()->getServerHash(),
					'ips'      => \array_filter(
						( new Ipify\Api() )->getMyIps(),
						fn( $ip ) => $this->isValidIp_PublicRemote( $ip )
					)
				];
				Utilities\Options\Transient::Set( 'my_server_ips', $IPs, MONTH_IN_SECONDS );
			}

			$this->myIPs = \is_array( $IPs[ 'ips' ] ) ? $IPs[ 'ips' ] : [];
		}
		return $this->myIPs;
	}

	/**
	 * @param $ip
	 */
	public function determineSourceFromIp( $ip ) :?string {
		return ( new FindSourceFromIp() )->run( (string)$ip );
	}

	/**
	 * @return $this
	 */
	public function setIpDetector( Utilities\Net\VisitorIpDetection $detector ) {
		$this->ipDetector = $detector;
		return $this;
	}
}