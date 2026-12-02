<?php declare( strict_types=1 );

namespace FernleafSystems\Wordpress\Plugin\Shield\Rules\Utility;

use FernleafSystems\Wordpress\Plugin\Shield\Rules;
use FernleafSystems\Wordpress\Plugin\Shield\Utilities\ErrorLog;

class ExtractSubConditions {

	private static array $ConditionDeps = [];

	private static array $AllConditions = [];

	/**
	 * @return array{classes: class-string<Rules\Conditions\Base>[], callables: callable[]}
	 * @throws \Exception
	 */
	public function fromRule( Rules\RuleVO $ruleVO ) :array {
		return $this->fromConditions( $ruleVO->conditions );
	}

	/**
	 * @return array{classes: class-string<Rules\Conditions\Base>[], callables: callable[]}
	 * @throws \Exception
	 */
	public function fromConditions( Rules\ConditionsVO $conditionsVO ) :array {
		$classes = [];
		$callables = [];

		if ( $conditionsVO->is_group ) {
			foreach ( $conditionsVO->conditions as $condition ) {
				$subConditions = $this->fromConditions( $condition );
				$classes = \array_merge( $classes, $subConditions[ 'classes' ] );
				$callables = \array_merge( $callables, $subConditions[ 'callables' ] );
			}
		}
		elseif ( $conditionsVO->is_single ) {
			$conditionClass = $conditionsVO->conditions;

			$classes[] = $conditionClass;

			// Does the condition have any sub conditions? Let's build them.
			if ( !isset( self::$ConditionDeps[ $conditionClass ] ) ) {

				if ( \in_array( $conditionClass, self::$AllConditions ) ) {
					throw new \Exception( sprintf( 'Found condition which may have a mutual dependency: %s', $conditionClass ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal: caught by AssignMinimumHooks::run() and logged with ErrorLog::write(); never shown.
				}

				if ( empty( $conditionClass ) || !\class_exists( $conditionClass ) ) {
					throw new \Exception( sprintf( 'A Condition class is referenced but does not exist: %s', $conditionClass ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal: caught by AssignMinimumHooks::run() and logged with ErrorLog::write(); never shown.
				}

				self::$AllConditions[] = $conditionClass;

				/** @var Rules\Conditions\Base $condition */
				$condition = new $conditionClass();
				self::$ConditionDeps[ $conditionClass ] = $this->fromConditions( $condition->getSubConditionsVO() );
			}

			$classes = \array_merge( $classes, self::$ConditionDeps[ $conditionClass ][ 'classes' ] );
			$callables = \array_merge( $callables, self::$ConditionDeps[ $conditionClass ][ 'callables' ] );
		}
		elseif ( $conditionsVO->is_callable ) {
			$callables[] = $conditionsVO->conditions;
		}
		else {
			ErrorLog::write( 'SHOULD NEVER GET HERE.' );
		}

		return [
			'classes'   => \array_unique( $classes ),
			'callables' => $callables,
		];
	}
}