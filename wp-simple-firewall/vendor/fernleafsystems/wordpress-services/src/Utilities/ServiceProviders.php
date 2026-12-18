<?php

namespace FernleafSystems\Wordpress\Services\Utilities;

use FernleafSystems\Wordpress\Services\Services;
use FernleafSystems\Wordpress\Services\Utilities\Integrations\WpHashes\Services\ProviderIPs;
use FernleafSystems\Wordpress\Services\Utilities\Options\Transient;

class ServiceProviders {

	// Must reflect the keys in the service providers api
	public const PROVIDER_BING = 'bing';
	public const PROVIDER_CLOUDFLARE = 'cloudflare';
	public const PROVIDER_DUCKDUCKGO = 'duckduckgo';
	public const PROVIDER_GTMETRIX = 'gtmetrix';
	public const PROVIDER_ICONTROLWP = 'icontrolwp';
	public const PROVIDER_MANAGEWP = 'managewp';
	public const PROVIDER_NODEPING = 'nodeping';
	public const PROVIDER_PAYPALIPN = 'paypal_ipn';
	public const PROVIDER_PINGDOM = 'pingdom';
	public const PROVIDER_SHIELD = 'shield';
	public const PROVIDER_STATUSCAKE = 'statuscake';
	public const PROVIDER_STRIPE = 'stripe';
	public const PROVIDER_UPTIMEROBOT = 'uptimerobot';
	public const PROVIDER_WORPDRIVE = 'worpdrive';
	public const PROVIDER_WPROCKET = 'wprocket';
	public const TYPES_CRAWLERS = 'crawlers';
	public const TYPES_SERVICES = 'services';

	private ?array $providers = null;

	public function clearProviders() :void {
		Transient::Delete( 'apto_provider_ips' );
	}

	/**
	 * Preserves provider order within each group and returns both groups, or an empty array if no source is usable.
	 * @return array<string,array<string,array>>
	 */
	public function getProviders() :array {
		if ( $this->providers === null ) {
			$providers = $this->normalizeProviders( Transient::Get( 'apto_provider_ips' ) );
			if ( empty( $providers ) ) {
				$providers = $this->normalizeProviders( ( new ProviderIPs() )->getIPs() );
				if ( empty( $providers ) ) {
					$raw = Services::Data()->readFileWithInclude( Services::DataDir( 'service_providers.json' ) );
					$providers = $this->normalizeProviders( \json_decode( (string)$raw, true ) );
				}
				Transient::Set( 'apto_provider_ips', $providers, HOUR_IN_SECONDS*6 );
			}
			$this->providers = $providers;
		}
		return $this->providers;
	}

	private function normalizeProviders( $data ) :array {
		$providers = [];
		foreach ( [ self::TYPES_SERVICES, self::TYPES_CRAWLERS ] as $type ) {
			if ( !\is_array( $data ) || !\is_array( $data[ $type ] ?? null ) ) {
				return [];
			}
			$providers[ $type ] = \array_filter( $data[ $type ], [ $this, 'isValidProvider' ], \ARRAY_FILTER_USE_BOTH );
			if ( empty( $providers[ $type ] ) ) {
				return [];
			}
		}
		return $providers;
	}

	private function isValidProvider( $provider, $slug ) :bool {
		if ( !\is_string( $slug ) || \trim( $slug ) === '' || !\is_array( $provider ) ) {
			return false;
		}
		if ( !\is_string( $provider[ 'name' ] ?? null ) || \trim( $provider[ 'name' ] ) === '' ) {
			return false;
		}
		if ( \array_key_exists( 'host_pattern', $provider ) && !\is_string( $provider[ 'host_pattern' ] ) ) {
			return false;
		}
		foreach ( [ 'type', 'agents', 'identity_user_agent_patterns' ] as $field ) {
			if ( \array_key_exists( $field, $provider ) && !$this->isStringList( $provider[ $field ] ) ) {
				return false;
			}
		}
		if ( \array_key_exists( 'ips', $provider ) ) {
			if ( !\is_array( $provider[ 'ips' ] ) ) {
				return false;
			}
			foreach ( $provider[ 'ips' ] as $version => $ranges ) {
				if ( ( $version !== 4 && $version !== 6 ) || !$this->isStringList( $ranges ) ) {
					return false;
				}
			}
		}
		return true;
	}

	private function isStringList( $values ) :bool {
		if ( !\is_array( $values ) ) {
			return false;
		}
		foreach ( $values as $value ) {
			if ( !\is_string( $value ) || \trim( $value ) === '' ) {
				return false;
			}
		}
		return true;
	}

	public function getProviders_Flat() :array {
		$result = [];
		foreach ( \array_keys( $this->getProviders() ) as $category ) {
			$result = \array_merge( $result, $this->getProviders()[ $category ] );
		}
		return $result;
	}

	public function getProviderInfo( string $slug ) :array {
		return $this->getProviders_Flat()[ $slug ] ?? [];
	}

	public function getProviderName( string $slug ) :string {
		return $this->getProviderInfo( $slug )[ 'name' ] ?? 'Unknown';
	}

	public function getProvidersOfType( string $type ) :array {
		return \array_keys( \array_filter(
			$this->getProviders_Flat(),
			fn( array $provider ) => \in_array( $type, $provider[ 'type' ] ?? [] )
		) );
	}

	public function getSearchProviders() :array {
		return $this->getProvidersOfType( 'search' );
	}

	public function getUptimeProviders() :array {
		return $this->getProvidersOfType( 'uptime' );
	}

	public function getWpSiteManagementProviders() :array {
		return $this->getProvidersOfType( 'wp_site_management' );
	}

	/**
	 * @return string[]
	 */
	public function getAllCrawlerUseragents() :array {
		$agents = [];
		foreach ( $this->getProviders()[ 'crawlers' ] ?? [] as $crawler ) {
			$agents = \array_merge( $agents, $crawler[ 'agents' ] ?? [] );
		}
		return $agents;
	}
}