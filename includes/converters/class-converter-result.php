<?php
declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

final class Jaksar_Converter_Converter_Result {

	public bool $success;
	public string $output_path;
	public int $size_before;
	public int $size_after;
	public ?string $error;
	public ?string $skipped_reason;

	/** No copy could look like the source, so one that an earlier version made must not stay either. */
	public bool $refused = false;

	/** Another attempt would end the same way. */
	public bool $final = false;

	public function __construct(
		bool $success,
		string $output_path = '',
		int $size_before = 0,
		int $size_after = 0,
		?string $error = null,
		?string $skipped_reason = null
	) {
		$this->success        = $success;
		$this->output_path    = $output_path;
		$this->size_before    = $size_before;
		$this->size_after     = $size_after;
		$this->error          = $error;
		$this->skipped_reason = $skipped_reason;
	}

	public static function ok( string $output_path, int $size_before, int $size_after ): self {
		return new self( true, $output_path, $size_before, $size_after );
	}

	public static function fail( string $error, bool $final = false ): self {
		$result        = new self( false, '', 0, 0, $error );
		$result->final = $final;

		return $result;
	}

	public static function skipped( string $reason ): self {
		return new self( false, '', 0, 0, null, $reason );
	}

	public static function refused( string $reason ): self {
		$result          = self::skipped( $reason );
		$result->refused = true;

		return $result;
	}
}
