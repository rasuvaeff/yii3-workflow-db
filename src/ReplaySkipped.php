<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3WorkflowDb;

/**
 * Rolls the transaction of {@see WorkflowTransaction} back when the transition
 * was not applied. Never leaves that class.
 *
 * @internal
 */
final class ReplaySkipped extends \RuntimeException {}
