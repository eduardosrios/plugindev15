<?php
/* TorqueHarbor modification 2026-10-28: namespace isolated with PHP-Scoper 0.18.20. Original license and copyright notices are retained. Dynamic lookup corrections are documented in THIRD-PARTY-NOTICES.md. */


declare (strict_types=1);
namespace TorqueHarborVendor\Sabberworm\CSS\RuleSet;

// @phpstan-ignore function.impossibleType
if (!\class_exists(RuleContainer::class, \false) && !\interface_exists(RuleContainer::class, \false)) {
    $aliasWasCreated = \class_alias(DeclarationList::class, RuleContainer::class);
    \assert($aliasWasCreated);
    // The test is expected to evaluate to false,
    // but allows for the deprecation notice to be picked up by IDEs like PHPStorm.
    // @phpstan-ignore function.impossibleType, booleanNot.alwaysTrue, booleanAnd.alwaysTrue
    if (!\class_exists(RuleContainer::class, \false) && !\interface_exists(RuleContainer::class, \false)) {
        /**
         * @deprecated in v9.2, will be removed in v10.0.  Use `DeclarationList` instead, which is a direct replacement.
         */
        interface RuleContainer
        {
        }
    }
}
