<?php
declare( strict_types = 1 );

/**
 * The condition list of a `@container` at-rule, e.g. `card (width > 400px), style(--a: 1)`.
 *
 * Math is always evaluated inside the conditions, like in media queries.
 *
 * @private
 */
class Less_Tree_ContainerQuery extends Less_Tree implements Less_Tree_HasValueProperty {

	/** @var Less_Tree_Value */
	public $value;

	/**
	 * @param Less_Tree_Value $value
	 */
	public function __construct( $value ) {
		$this->value = $value;
	}

	public function accept( $visitor ) {
		$this->value = $visitor->visitObj( $this->value );
	}

	public function genCSS( ?Less_Environment $context, $output ) {
		$this->value->genCSS( $context, $output );
	}

	/**
	 * @param Less_Environment $env
	 * @return self
	 */
	public function compile( $env ) {
		$mathBypass = false;
		if ( !$env->mathOn ) {
			$mathBypass = true;
			$env->mathOn = true;
		}

		$value = $this->value->compile( $env );

		if ( $mathBypass ) {
			$env->mathOn = false;
		}

		return new self( $value );
	}

}
