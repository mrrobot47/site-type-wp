<?php

use EE\ExitException;
use EE\Tests\SiteType\SiteTypeTestCase;
use EE\Tests\SiteType\StopCreate;

/**
 * `ee site create --type=wp --php=<v>` input by input: EE's synopsis check, what create() stores or prompts, the compose
 * image, and drift between the class constants, the create() docblock and the README.
 *
 * Expected values are written out here, not read from the class, so the pre-constant code is tested on behaviour.
 * Prompt cases run create() in a child PHPUnit process (test_child_probe()): EE::confirm() writes to STDOUT, reads STDIN
 * and exits when declined.
 */
class PhpVersionTest extends SiteTypeTestCase {

	const SITE_CLASS = 'EE\Site\Type\WordPress';
	const SITE_TYPE  = 'wp';

	const DEFAULT_VERSION = '8.5';
	const VERSIONS        = [ '5.6', '7.0', '7.2', '7.3', '7.4', '8.0', '8.1', '8.2', '8.3', '8.4', '8.5', '8.6', 'latest' ];

	const PROBE_ENV  = 'EE_PHP_VERSION_PROBE';
	const PROBE_MARK = 'PHP-VERSION-PROBE ';

	/** Inputs that EE's synopsis check lets through although they aren't listed: it compares loosely against Spyc floats. */
	const LOOSE = [ '8', '8.10', '08.5', '08.4', '8.40', '8.50', '8.60', '8e0', '8.5e0', '7', '5.60', ' 8.5', '8.5 ', "8.5\t" ];

	/** Inputs the synopsis check rejects on every PHP version. */
	const INVALID = [ '7.1', '8.7', '8.9', '9.0', '5.5', 'abc', '', '0', '-8.5', 'php8.5' ];

	/** Inputs that pass the synopsis check only on PHP 7, where '8.5abc' == 8.5 compares as numbers. */
	const PHP7_LOOSE = [ '8.5abc', '8.5.0' ];

	/** @return array Every input as [ label => [ value ] ]; `true` is a bare `--php`, null an omitted one. */
	private static function inputs() {
		$inputs = [ 'omitted' => null ];
		foreach ( array_merge( self::VERSIONS, self::LOOSE, self::INVALID, self::PHP7_LOOSE ) as $php ) {
			$inputs[ var_export( $php, true ) ] = $php;
		}
		$inputs['bare --php'] = true;

		return $inputs;
	}

	/** @return bool Whether EE's synopsis check accepts $php. */
	private static function passes_synopsis( $php ) {
		if ( in_array( $php, self::INVALID, true ) ) {
			return false;
		}

		return in_array( $php, self::PHP7_LOOSE, true ) ? PHP_MAJOR_VERSION < 8 : true;
	}

	/**
	 * What create() does with $php when it gets it as is: [ 'stored' => string, 'prompt' => string|null ] or [ 'error' => string ].
	 */
	private static function create_outcome( $php ) {
		if ( null === $php ) {
			return [ 'stored' => self::DEFAULT_VERSION, 'prompt' => null ];
		}
		if ( in_array( $php, self::VERSIONS, true ) ) {
			// `latest` is stored as the default version, so a later default bump can't move the site's image away from its PHP config.
			return [ 'stored' => 'latest' === $php ? self::DEFAULT_VERSION : $php, 'prompt' => null ];
		}
		$fallbacks = [
			' 8.5'   => [ '8.5', null ],
			'8.5 '   => [ '8.5', null ],
			"8.5\t"  => [ '8.5', null ],
			'8'      => [ '8.5', '8 yet' ],
			'8.10'   => [ '8.5', '8.10 yet' ],
			'08.5'   => [ '8.5', '08.5 yet' ],
			'08.4'   => [ '8.5', '08.4 yet' ],
			'8.40'   => [ '8.5', '8.40 yet' ],
			'8.50'   => [ '8.5', '8.50 yet' ],
			'8.60'   => [ '8.5', '8.60 yet' ],
			'8e0'    => [ '8.5', '8e0 yet' ],
			'8.5e0'  => [ '8.5', '8.5e0 yet' ],
			'8.7'    => [ '8.5', '8.7 yet' ],
			'8.9'    => [ '8.5', '8.9 yet' ],
			'7'      => [ '7.4', '7 yet' ],
			'7.1'    => [ '7.4', '7.1 yet' ],
			'5.60'   => [ '5.6', '5.60' ],
			'5.5'    => [ '5.6', '5.5' ],
		];
		if ( is_string( $php ) && isset( $fallbacks[ $php ] ) ) {
			list( $stored, $old ) = $fallbacks[ $php ];

			return [ 'stored' => $stored, 'prompt' => null === $old ? null : sprintf( 'EEv4 does not support PHP %s. Continue with PHP %s? [y/n] ', $old, $stored ) ];
		}

		// 9.0, abc, '', 0, -8.5, php8.5, 8.5abc, 8.5.0 and a bare --php (true, i.e. "1").
		return [ 'error' => 'Unsupported PHP version: ' . ( true === $php ? '1' : $php ) ];
	}

	public function synopsis_inputs() {
		$cases = [];
		foreach ( self::inputs() as $label => $php ) {
			if ( null !== $php ) {
				$cases[ $label ] = [ $php, self::passes_synopsis( $php ) ];
			}
		}

		return $cases;
	}

	/**
	 * The synopsis layer alone, as EE's dispatcher runs it (Subcommand::validate_args() on the real docblock).
	 *
	 * @dataProvider synopsis_inputs
	 */
	public function test_synopsis_check( $php, $accepted ) {
		if ( ! $accepted ) {
			$this->assert_ee_error(
				function () use ( $php ) {
					$this->create_args( [ 'example.test' ], [ 'php' => $php ] );
				},
				"Invalid value specified for 'php'"
			);

			return;
		}
		list( , $assoc_args ) = $this->create_args( [ 'example.test' ], [ 'php' => $php ] );
		$this->assertSame( $php, $assoc_args['php'], 'passed to create() unchanged' );
	}

	public function test_omitted_php_reaches_create_as_the_docblock_default_float() {
		list( , $assoc_args ) = $this->create_args( [ 'example.test' ], [] );
		$this->assertIsFloat( $assoc_args['php'] );
		$this->assertSame( self::DEFAULT_VERSION, (string) $assoc_args['php'] );
	}

	public function accepted_inputs() {
		$cases = [];
		foreach ( self::inputs() as $label => $php ) {
			$outcome = self::create_outcome( $php );
			if ( ( null === $php || self::passes_synopsis( $php ) ) && isset( $outcome['stored'] ) && null === $outcome['prompt'] ) {
				$cases[ $label ] = [ $php, $outcome['stored'] ];
			}
		}

		return $cases;
	}

	/**
	 * Inputs create() takes without a prompt: stored as the exact string, and the compose file runs an image img-versions.json pins.
	 *
	 * @dataProvider accepted_inputs
	 */
	public function test_accepted_input_is_stored_as_a_string_and_runs_its_image( $php, $stored ) {
		$site = $this->make_site();
		$this->assertSame( 'proxy-check', $this->run_create( $site, 'example.test', null === $php ? [] : [ 'php' => $php ] ) );
		$this->assertSame( $stored, $site->site_data['php_version'] );

		$image = 'easyengine/php' . $stored;
		$this->assertArrayHasKey( $image, \EE\Utils\get_image_versions() );
		$this->assertSame( self::image( $image ), $this->compose_php_image( $site->site_data['php_version'] ) );
	}

	/** SC-60: `--php=latest` is stored as DEFAULT_PHP_VERSION, and the compose file, custom.ini and `sites` row get that version. */
	public function test_latest_is_stored_as_the_default_version() {
		$site = $this->make_site();
		$this->assertSame( 'proxy-check', $this->run_create( $site, 'example.test', [ 'php' => 'latest' ] ) );
		$default = constant( self::SITE_CLASS . '::DEFAULT_PHP_VERSION' );
		$this->assertSame( $default, $site->site_data['php_version'] );
		$this->assertSame( self::DEFAULT_VERSION, $default );

		list( $image, $ini, $row ) = $this->stored_site( $site->site_data['php_version'] );
		$this->assertSame( self::image( 'easyengine/php' . $default ), $image );
		$this->assertStringContainsString( 'sendmail_path = /usr/bin/msmtp -t', $ini );
		$this->assertSame( $default, $row['php_version'] );
	}

	/** Rows stored as `latest` by older releases still run the default image. */
	public function test_latest_runs_the_same_image_as_the_default() {
		$site = $this->make_site();
		$this->run_create( $site, 'example.test' );
		$this->assertSame( $this->compose_php_image( $site->site_data['php_version'] ), $this->compose_php_image( 'latest' ) );
	}

	public function create_cases() {
		$cases = [];
		foreach ( self::inputs() as $label => $php ) {
			$outcome = self::create_outcome( $php );
			$prompts = ! empty( $outcome['prompt'] );
			foreach ( [ 'synopsis', 'direct' ] as $mode ) {
				$rejected = 'synopsis' === $mode && null !== $php && ! self::passes_synopsis( $php );
				$expected = $rejected ? [ 'error' => "Invalid value specified for 'php'" ] : $outcome;
				$cases[ "$mode $label, answer y" ] = [ $mode, $php, false, "y\n", $expected ];
				if ( ! $rejected && $prompts ) {
					$cases[ "$mode $label, answer n" ]  = [ $mode, $php, false, "n\n", [ 'declined' => $outcome['prompt'] ] ];
					$cases[ "$mode $label, no stdin" ] = [ $mode, $php, false, '', [ 'declined' => $outcome['prompt'] ] ];
				}
				// --yes skips the prompt and takes the fallback.
				$cases[ "$mode $label, --yes" ] = [ $mode, $php, true, '', isset( $expected['prompt'] ) ? [ 'stored' => $expected['stored'], 'prompt' => null ] : $expected ];
			}
		}

		return $cases;
	}

	/**
	 * create() per input, through the synopsis check ('synopsis') or called with the raw value ('direct', e.g. a caller that skips the dispatcher).
	 *
	 * @dataProvider create_cases
	 */
	public function test_create_outcome( $mode, $php, $yes, $stdin, array $expected ) {
		list( $code, $out, $err ) = $this->run_child( [ 'mode' => $mode, 'omitted' => null === $php, 'php' => $php, 'yes' => $yes ], $stdin );
		preg_match_all( '/EEv4 does not support PHP .*? \[y\/n\] /s', $out, $prompts );
		$found = preg_match( '/^' . preg_quote( self::PROBE_MARK, '/' ) . '(.*)$/m', $out, $m );

		if ( isset( $expected['declined'] ) ) {
			$this->assertSame( [ $expected['declined'] ], $prompts[0], $out );
			$this->assertSame( 0, $found, 'create() went on after the prompt was declined' );
			$this->assertSame( 1, $code, $err );
			$this->assertStringContainsString( 'exit() was called during PhpVersionTest::test_child_probe', $err );

			return;
		}

		$this->assertSame( 1, $found, "No probe result.\nSTDOUT: $out\nSTDERR: $err" );
		$this->assertSame( 0, $code, $out . $err );
		$result = json_decode( $m[1], true );
		if ( isset( $expected['error'] ) ) {
			$this->assertSame( [], $prompts[0] );
			$this->assertArrayHasKey( 'error', $result, $m[1] );
			$this->assertStringContainsString( $expected['error'], $result['error'] );

			return;
		}
		$this->assertSame( null === $expected['prompt'] ? [] : [ $expected['prompt'] ], $prompts[0], $out );
		$this->assertSame( 'proxy-check', $result['stop'] ?? $m[1] );
		$this->assertSame( $expected['stored'], $result['php_version'] );
	}

	/**
	 * Child half of test_create_outcome(): one create() for the case in PROBE_ENV, its outcome printed to STDOUT.
	 *
	 * @group child-probe
	 */
	public function test_child_probe() {
		$case = json_decode( (string) getenv( self::PROBE_ENV ), true );
		$this->assertIsArray( $case, 'Run by test_create_outcome() only.' );
		$site   = $this->make_site();
		$given  = $case['yes'] ? [ 'yes' => true ] : [];
		$result = [];
		try {
			if ( 'synopsis' === $case['mode'] && ! $case['omitted'] ) {
				$given['php'] = $case['php'];
			}
			list( $args, $assoc_args ) = $this->create_args( [ 'example.test' ], $given );
			if ( 'direct' === $case['mode'] ) {
				unset( $assoc_args['php'] );
				if ( ! $case['omitted'] ) {
					$assoc_args['php'] = $case['php'];
				}
			}
			$site->create( $args, $assoc_args );
			$result['stop'] = 'completed';
		} catch ( StopCreate $e ) {
			$result['stop'] = $e->point;
		} catch ( ExitException $e ) {
			$result['error'] = $this->stderr();
		}
		$result['php_version'] = $site->site_data['php_version'] ?? null;
		fwrite( STDOUT, "\n" . self::PROBE_MARK . json_encode( $result ) . "\n" );
	}

	public function test_docblock_default_is_the_default_constant() {
		$php = $this->create_param_args( 'php' );
		$this->assertSame( constant( self::SITE_CLASS . '::DEFAULT_PHP_VERSION' ), (string) $php['default'] );
		$this->assertSame( self::DEFAULT_VERSION, constant( self::SITE_CLASS . '::DEFAULT_PHP_VERSION' ) );
	}

	public function test_docblock_options_are_the_supported_versions() {
		$php = $this->create_param_args( 'php' );
		$this->assertSame( constant( self::SITE_CLASS . '::SUPPORTED_PHP_VERSIONS' ), array_map( 'strval', $php['options'] ) );
		$this->assertSame( self::VERSIONS, constant( self::SITE_CLASS . '::SUPPORTED_PHP_VERSIONS' ) );
	}

	public function test_docblock_description_lists_the_supported_versions() {
		$doc = ( new \ReflectionMethod( self::SITE_CLASS, 'create' ) )->getDocComment();
		$this->assertSame( 1, preg_match( '/\[--php=<php-version>\]\s*\*\s*: (.*)$/m', $doc, $m ) );
		$this->assertSame( constant( self::SITE_CLASS . '::SUPPORTED_PHP_VERSIONS' ), self::listed_versions( $m[1] ) );
	}

	/** The README is generated from the docblocks (`ee scaffold package-readme`), so every `--php` block there must match too. */
	public function test_readme_php_blocks_match_the_constants() {
		$readme = file_get_contents( dirname( __DIR__, 2 ) . '/README.md' );
		preg_match_all( '/^\t\[--php=<php-version>\]\n\t\t(.*)\n\t\t---\n((?:\t\t.*\n)*?)\t\t---\n/m', $readme, $blocks, PREG_SET_ORDER );
		$this->assertCount( substr_count( $readme, "\t[--php=<php-version>]\n" ), $blocks, 'every --php block parsed' );
		$this->assertNotEmpty( $blocks );
		foreach ( $blocks as $block ) {
			$this->assertSame( constant( self::SITE_CLASS . '::SUPPORTED_PHP_VERSIONS' ), self::listed_versions( $block[1] ) );
			$this->assertSame( 1, preg_match( '/^\t\tdefault: (.*)$/m', $block[2], $default ) );
			$this->assertSame( constant( self::SITE_CLASS . '::DEFAULT_PHP_VERSION' ), $default[1] );
			preg_match_all( '/^\t\t\t- (.*)$/m', $block[2], $options );
			$this->assertSame( constant( self::SITE_CLASS . '::SUPPORTED_PHP_VERSIONS' ), $options[1] );
		}
	}

	public function test_every_supported_version_has_an_image() {
		$versions = \EE\Utils\get_image_versions();
		foreach ( constant( self::SITE_CLASS . '::SUPPORTED_PHP_VERSIONS' ) as $php ) {
			if ( 'latest' !== $php ) {
				$this->assertNotEmpty( $versions[ 'easyengine/php' . $php ] ?? null, $php );
			}
		}
	}

	/** @return string[] The versions of "… Currently only supports PHP 5.6, 7.0, … and latest." */
	private static function listed_versions( $description ) {
		if ( ! preg_match( '/supports PHP (.*)\.$/', trim( $description ), $m ) ) {
			return [];
		}

		return preg_split( '/,\s*(?:and\s+)?|\s+and\s+/', $m[1] );
	}

	/** @return array [ compose php image, custom.ini, `sites` row ] that configure_site_files() and create_site_db_entry() write for $php_version. */
	private function stored_site( $php_version ) {
		$site            = $this->make_site();
		$site->site_data = [
			'site_type'              => 'wp',
			'site_url'               => 'example.test',
			'site_fs_path'           => WEBROOT . 'example.test',
			'app_sub_type'           => 'wp',
			'app_admin_url'          => 'Example',
			'app_admin_email'        => 'boss@example.test',
			'app_admin_username'     => 'boss',
			'app_admin_password'     => 'Secret123',
			'alias_domains'          => 'example.test',
			'cache_host'             => '',
			'proxy_cache'            => 'off',
			'db_host'                => 'global-db',
			'db_port'                => '3306',
			'db_name'                => 'example_test',
			'db_user'                => 'example.test-AbC123',
			'db_password'            => 'dbpass',
			'db_root_password'       => '',
			'site_ssl'               => '',
			'site_ssl_wildcard'      => false,
			'php_version'            => $php_version,
			'site_container_fs_path' => '/var/www/htdocs',
		];
		self::set_property( $site, 'cache_type', false );
		self::set_property( $site, 'skip_install', false );
		mkdir( $site->site_data['site_fs_path'] );
		self::call_private( $site, 'configure_site_files' );
		self::call_private( $site, 'create_site_db_entry' );
		$root = $site->site_data['site_fs_path'];
		$rows = \EE\Tests\TestDB::rows( 'sites' );
		$this->assertCount( 1, $rows );

		return [
			self::yaml( file_get_contents( "$root/docker-compose.yml" ) )['services']['php']['image'],
			file_get_contents( "$root/config/php/php/conf.d/custom.ini" ),
			$rows[0],
		];
	}

	/** @return string The php service image of a plain site's compose file with $php_version, as dump_docker_compose_yml() writes it. */
	private function compose_php_image( $php_version ) {
		$site            = $this->make_site();
		$site->site_data = [
			'site_type'     => self::SITE_TYPE,
			'site_url'      => 'example.test',
			'site_fs_path'  => WEBROOT . 'example.test',
			'app_sub_type'  => 'wp',
			'cache_host'    => '',
			'db_host'       => 'global-db',
			'site_ssl'      => '',
			'php_version'   => $php_version,
			'alias_domains' => 'example.test',
		];
		$site->dump_docker_compose_yml( [ 'nohttps' => true ] );

		return self::yaml( file_get_contents( WEBROOT . 'example.test/docker-compose.yml' ) )['services']['php']['image'];
	}

	/** @return array [ exit code, STDOUT, STDERR ] of test_child_probe() run for $case in a child PHPUnit, with $stdin on its STDIN. */
	private function run_child( array $case, $stdin ) {
		$command = [
			PHP_BINARY,
			'-d',
			'auto_prepend_file=' . EE_ROOT . '/tests/phpunit/prepend.php',
			EE_ROOT . '/vendor/bin/phpunit',
			'-c',
			dirname( __DIR__, 2 ) . '/phpunit.xml.dist',
			'--group',
			'child-probe',
			'--filter',
			'/PhpVersionTest::test_child_probe$/',
		];
		$env     = array_merge( getenv(), [ self::PROBE_ENV => json_encode( $case ) ] );
		$process = proc_open( $command, [ [ 'pipe', 'r' ], [ 'pipe', 'w' ], [ 'pipe', 'w' ] ], $pipes, EE_ROOT, $env );
		$this->assertIsResource( $process );
		fwrite( $pipes[0], $stdin );
		fclose( $pipes[0] );
		$out = stream_get_contents( $pipes[1] );
		$err = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );

		return [ proc_close( $process ), $out, $err ];
	}
}
