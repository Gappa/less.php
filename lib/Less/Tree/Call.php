<?php
declare( strict_types = 1 );

/**
 * @private
 * @see less-3.13.1.js#Call.prototype
 */
class Less_Tree_Call extends Less_Tree {
	/** @var string */
	public $name;
	/** @var Less_Tree[] */
	public $args;
	/** @var bool */
	public $calc;

	/**
	 * CSS functions that are not Less functions, and whose arguments are output
	 * without evaluating math, like `calc()` (variables are still substituted).
	 *
	 * - Math functions, as the browser can evaluate operations on mixed units,
	 *   e.g. `clamp(1rem, 2.5vw + 1rem, 3rem)`.
	 * - Color functions, where `/` separates the alpha value, e.g. `oklch(70% 0.1 200 / 50%)`.
	 */
	private const CALC_FUNCTIONS = [
		'calc' => true,
		'calc-size' => true,
		'clamp' => true,
		'rem' => true,
		'sign' => true,
		'hypot' => true,
		'log' => true,
		'exp' => true,
		'atan2' => true,
		'hwb' => true,
		'lab' => true,
		'lch' => true,
		'oklab' => true,
		'oklch' => true,
	];

	/**
	 * CSS math functions that are also Less functions. If their arguments cannot be
	 * evaluated by Less, e.g. `round(var(--x) * 2, 1px)`, they are output like `calc()`.
	 */
	private const CSS_MATH_FUNCTIONS = [
		'min' => true,
		'max' => true,
		'round' => true,
		'mod' => true,
		'abs' => true,
		'sqrt' => true,
		'pow' => true,
		'sin' => true,
		'cos' => true,
		'tan' => true,
		'asin' => true,
		'acos' => true,
		'atan' => true,
	];
	/** @var int */
	public $index;
	/** @var array|null */
	public $currentFileInfo;

	public function __construct( $name, $args, $index, $currentFileInfo = null ) {
		$this->name = $name;
		$this->args = $args;
		$this->calc = isset( self::CALC_FUNCTIONS[ strtolower( $name ) ] );
		$this->index = $index;
		$this->currentFileInfo = $currentFileInfo;
	}

	public function accept( $visitor ) {
		$this->args = $visitor->visitArray( $this->args );
	}

	/**
	 * @see less-3.13.1.js#functionCaller.prototype.call
	 */
	private function functionCaller( $function, array $arguments, $env, $evalArgs ) {
		// This code is terrible and should be replaced as per this issue...
		// https://github.com/less/less.js/issues/2477
		$filtered = [];

		if ( $evalArgs !== false ) {
			foreach ( $arguments as $a ) {
				$filtered[] = $a->compile( $env );
			}
			$arguments = $filtered;
			$filtered = [];
		}

		foreach ( $arguments as $argument ) {
			if ( $argument instanceof Less_Tree_Comment ) {
				continue;
			}
			$filtered[] = $argument;
		}
		foreach ( $filtered as $index => $argument ) {
			if ( $argument instanceof Less_Tree_Expression ) {
				$filtered[$index] = $argument->mapToFunctionCallArgument();
			}
		}

		return $function( ...$filtered );
	}

	/**
	 * @param Less_Environment $env
	 * @return void
	 */
	private function exitCalc( $env, $currentMathContext ) {
		if ( $this->calc || $env->inCalc ) {
			$env->exitCalc();
		}
		$env->mathOn = $currentMathContext;
	}

	//
	// When evaluating a function call,
	// we either find the function in Less_Functions,
	// in which case we call it, passing the evaluated arguments,
	// or we simply print it out as it literal CSS.
	//
	// The reason why we compile the arguments, is in the case one
	// of them is a LESS variable that only PHP knows the value of,
	// like: `saturate(@mycolor)`.
	// The function should receive the value, not the variable.
	// TODO less.js#3.13.1 provide better parity with upstream.
	public function compile( $env ) {
		/**
		 * Turn off math for calc(), and switch back on for evaluating nested functions
		 */
		$currentMathContext = $env->mathOn;
		$env->mathOn = !$this->calc;
		$evalArgs = null;

		if ( $this->calc || $env->inCalc ) {
			$env->enterCalc();
		}
		$nameLC = strtolower( $this->name );

		$args = [];

		switch ( $nameLC ) {
			case '%':
				$nameLC = '_percent';
				break;
			case 'get-unit':
				$nameLC = 'getunit';
				break;
			case 'data-uri':
				$nameLC = 'datauri';
				break;
			case 'svg-gradient':
				$nameLC = 'svggradient';
				break;
			case 'image-size':
				$nameLC = 'imagesize';
				break;
			case 'image-width':
				$nameLC = 'imagewidth';
				break;
			case 'image-height':
				$nameLC = 'imageheight';
				break;
			case 'if':
				$evalArgs = false;
				break;
		}

		$result = null;
		if ( $nameLC === 'default' ) {
			$result = Less_Tree_DefaultFunc::compile();
		} else {
			$func = null;
			$functions = new Less_Functions( $env, $this->currentFileInfo );
			$funcBuiltin = [ $functions, $nameLC ];
			// Avoid method_exists() as that considers private utility functions too
			if ( is_callable( $funcBuiltin ) ) {
				$func = $funcBuiltin;
			} elseif ( isset( $env->functions[$nameLC] ) && is_callable( $env->functions[$nameLC] ) ) {
				$func = $env->functions[$nameLC];
			}
			// If the function name isn't known to LESS, output it unchanged as CSS.
			if ( $func ) {
				try {
					$result = $this->functionCaller( $func, $this->args, $env, $evalArgs );
					$this->exitCalc( $env, $currentMathContext );

				} catch ( Exception $e ) {
					if ( $func === $funcBuiltin
						&& isset( self::CSS_MATH_FUNCTIONS[$nameLC] )
						&& $e instanceof Less_Exception_Compiler
						&& str_starts_with( $e->getMessage(), 'Operation on an invalid type' )
					) {
						// Output CSS math function as-is, see CSS_MATH_FUNCTIONS
						$env->mathOn = false;
						foreach ( $this->args as $a ) {
							$args[] = $a->compile( $env );
						}
						$this->exitCalc( $env, $currentMathContext );
						return new self( $this->name, $args, $this->index, $this->currentFileInfo );
					}

					// Preserve original trace, especially from custom functions.
					// https://github.com/wikimedia/less.php/issues/38

					// Check if 'error evaluating function' is the start of the error message
					// less.js does this by checking if line and column already set
					if ( str_starts_with( $e->getMessage(), 'error evaluating function' ) ) {
						throw $e;
					}

					throw new Less_Exception_Compiler(
							'error evaluating function `' . $this->name . '`' . ( $e->getMessage() ? ': ' . $e->getMessage() : '' ),
							$e,
							$this->index,
							$this->currentFileInfo
						);
				}
			}
		}

		if ( $result !== null ) {
			return $result;
		}
		foreach ( $this->args as $a ) {
			$args[] = $a->compile( $env );
		}
		$this->exitCalc( $env, $currentMathContext );

		return new self( $this->name, $args, $this->index, $this->currentFileInfo );
	}

	public function genCSS( ?Less_Environment $context, $output ) {
		$output->add( $this->name . '(', $this->currentFileInfo, $this->index );
		$args_len = count( $this->args );
		for ( $i = 0; $i < $args_len; $i++ ) {
			$this->args[$i]->genCSS( $context, $output );
			if ( $i + 1 < $args_len ) {
				$output->add( ', ' );
			}
		}

		$output->add( ')' );
	}

}
