<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Core\Databases\Common;

use FernleafSystems\Wordpress\Services\Services;

class AlignTableWithSchema {

	/**
	 * @var TableSchema
	 */
	private $schema;

	/**
	 * @var string[]|null
	 */
	private $cols = null;

	public function __construct( TableSchema $schema ) {
		$this->schema = $schema;
	}

	public function isAligned() :bool {
		$colsActual = $this->getColumnsActual();
		$colsSchema = $this->schema->getColumnNames();
		\sort( $colsActual, \SORT_STRING );
		\sort( $colsSchema, \SORT_STRING );
		return $colsActual === $colsSchema;
	}

	public function align() {
		$DB = Services::WpDb();
		if ( !$DB->tableExists( $this->schema->table ) ) {
			$DB->doSql( $this->schema->buildCreate() );
			$DB->clearResultShowTables();
		}
		else {
			$this->alignColumns();
		}
	}

	private function alignColumns() {
		$DB = Services::WpDb();
		$colsUpdated = false;

		$colsActual = $this->getColumnsActual();
		// An existing table cannot have zero columns. A failed DESCRIBE gives us no basis for ALTER.
		if ( empty( $colsActual ) ) {
			return;
		}
		$colsSchema = $this->schema->getColumnNames();

		// Are columns missing?
		foreach ( \array_diff( $colsSchema, $colsActual ) as $col ) {
			$this->addColumn( $col );
			$colsUpdated = true;
		}

		// Extra columns?
		foreach ( \array_diff( $colsActual, $colsSchema ) as $col ) {
			$DB->doSql( sprintf( 'ALTER TABLE `%s` DROP `%s`;', $this->schema->table, $col ) );
			$colsUpdated = true;
		}

		if ( $colsUpdated ) {
			$this->cols = null;
		}
	}

	private function addColumn( string $col ) {
		$colsSchema = $this->schema->enumerateColumns();
		$names = \array_keys( $colsSchema );
		$index = \array_search( $col, $names, true );
		if ( $index !== false ) {
			$position = $index === 0 ? 'FIRST' : 'AFTER '.$names[ $index - 1 ];

			Services::WpDb()->doSql( sprintf( 'ALTER TABLE `%s` ADD COLUMN %s %s %s;',
				$this->schema->table,
				$col,
				$colsSchema[ $col ],
				$position
			) );
		}
	}

	/**
	 * @return string[]
	 */
	private function getColumnsActual() :array {
		if ( $this->cols === null ) {
			$this->cols = \array_map( '\strtolower', Services::WpDb()->getColumnsForTable( $this->schema->table ) );
		}
		return $this->cols;
	}
}