<?php
/**
 * A small $wpdb stand-in backed by mysqli (just the methods the plugin uses).
 *
 * @package PlanIt_Event_Tickets
 */

class TWTK_Test_Wpdb {

	public $prefix        = 'wptest_';
	public $options       = 'wptest_options';
	public $rows_affected = 0;
	public $insert_id     = 0;
	public $last_error    = '';
	/** Statements run through query/get_* (reads and writes), for the no-per-row-queries tests. */
	public $num_queries   = 0;

	/** @var mysqli|null */
	private $db;

	/**
	 * Connect using TWTK_TEST_DB_* environment variables; null connection when not configured.
	 *
	 * @return self
	 */
	public static function connect_from_env() {
		$self = new self();
		$host = getenv( 'TWTK_TEST_DB_HOST' );
		if ( ! $host ) {
			return $self;
		}
		$self->db = self::open();
		return $self;
	}

	/**
	 * Open a fresh connection (used by forked workers).
	 *
	 * @return mysqli
	 */
	public static function open() {
		mysqli_report( MYSQLI_REPORT_OFF );
		$db = new mysqli(
			(string) getenv( 'TWTK_TEST_DB_HOST' ),
			(string) getenv( 'TWTK_TEST_DB_USER' ),
			(string) getenv( 'TWTK_TEST_DB_PASS' ),
			(string) getenv( 'TWTK_TEST_DB_NAME' ),
			(int) getenv( 'TWTK_TEST_DB_PORT' )
		);
		if ( $db->connect_errno ) {
			throw new RuntimeException( 'DB connect failed: ' . $db->connect_error );
		}
		$db->set_charset( 'utf8mb4' );
		return $db;
	}

	public function has_db() {
		return null !== $this->db;
	}

	/** Replace the connection (after fork). */
	public function reconnect() {
		$this->db = self::open();
	}

	public function suppress_errors( $suppress = true ) {
		return false;
	}

	public function get_charset_collate() {
		return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci';
	}

	public function esc_like( $text ) {
		return addcslashes( (string) $text, '_%\\' );
	}

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$i = 0;
		return preg_replace_callback(
			'/%([sdf%])/',
			function ( $m ) use ( &$args, &$i ) {
				if ( '%' === $m[1] ) {
					return '%';
				}
				$value = $args[ $i++ ];
				if ( 'd' === $m[1] ) {
					return (string) (int) $value;
				}
				if ( 'f' === $m[1] ) {
					return (string) (float) $value;
				}
				return "'" . $this->db->real_escape_string( (string) $value ) . "'";
			},
			$query
		);
	}

	public function query( $sql ) {
		++$this->num_queries;
		$result              = $this->db->query( $sql );
		$this->last_error    = $this->db->error;
		$this->rows_affected = max( 0, (int) $this->db->affected_rows );
		$this->insert_id     = (int) $this->db->insert_id;
		if ( false === $result ) {
			return false;
		}
		if ( $result instanceof mysqli_result ) {
			$result->free();
			return true;
		}
		return $this->rows_affected;
	}

	public function get_var( $sql ) {
		++$this->num_queries;
		$result = $this->db->query( $sql );
		if ( ! $result instanceof mysqli_result ) {
			return null;
		}
		$row = $result->fetch_row();
		$result->free();
		return $row ? $row[0] : null;
	}

	public function get_col( $sql ) {
		++$this->num_queries;
		$out    = array();
		$result = $this->db->query( $sql );
		if ( $result instanceof mysqli_result ) {
			while ( $row = $result->fetch_row() ) {
				$out[] = $row[0];
			}
			$result->free();
		}
		return $out;
	}

	public function get_row( $sql, $output = ARRAY_A ) {
		$rows = $this->get_results( $sql, $output );
		return $rows ? $rows[0] : null;
	}

	public function get_results( $sql, $output = ARRAY_A ) {
		++$this->num_queries;
		$out    = array();
		$result = $this->db->query( $sql );
		$this->last_error = $this->db->error;
		if ( $result instanceof mysqli_result ) {
			while ( $row = $result->fetch_assoc() ) {
				$out[] = $row;
			}
			$result->free();
		}
		return $out;
	}

	private function esc_value( $value ) {
		if ( null === $value ) {
			return 'NULL';
		}
		if ( is_int( $value ) ) {
			return (string) $value;
		}
		return "'" . $this->db->real_escape_string( (string) $value ) . "'";
	}

	public function insert( $table, $data ) {
		$cols = array();
		$vals = array();
		foreach ( $data as $key => $value ) {
			$cols[] = '`' . $key . '`';
			$vals[] = $this->esc_value( $value );
		}
		$r = $this->query( "INSERT INTO `{$table}` (" . implode( ',', $cols ) . ') VALUES (' . implode( ',', $vals ) . ')' );
		return false === $r ? false : 1;
	}

	private function where_sql( array $where ) {
		$parts = array();
		foreach ( $where as $key => $value ) {
			$parts[] = null === $value ? "`{$key}` IS NULL" : "`{$key}` = " . $this->esc_value( $value );
		}
		return implode( ' AND ', $parts );
	}

	public function update( $table, $data, $where ) {
		$sets = array();
		foreach ( $data as $key => $value ) {
			$sets[] = "`{$key}` = " . $this->esc_value( $value );
		}
		return $this->query( "UPDATE `{$table}` SET " . implode( ',', $sets ) . ' WHERE ' . $this->where_sql( $where ) );
	}

	public function delete( $table, $where ) {
		return $this->query( "DELETE FROM `{$table}` WHERE " . $this->where_sql( $where ) );
	}

	/** Run raw DDL for test setup. */
	public function raw( $sql ) {
		return $this->db->query( $sql );
	}
}
