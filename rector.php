<?php

declare(strict_types=1);

use Rector\CodeQuality\Rector\CallLike\AddNameToBooleanArgumentRector;
use Rector\CodeQuality\Rector\CallLike\AddNameToNullArgumentRector;
use Rector\CodingStyle\Rector\Stmt\NewlineAfterStatementRector;
use Rector\Config\RectorConfig;
use Rector\Naming\Rector\Assign\RenameVariableToMatchMethodCallReturnTypeRector;
use Rector\Naming\Rector\Class_\RenamePropertyToMatchTypeRector;
use Rector\Naming\Rector\ClassMethod\RenameVariableToMatchNewTypeRector;
use Rector\PHPUnit\Set\PHPUnitSetList;
use Rector\Set\ValueObject\LevelSetList;

return RectorConfig::configure()
                ->withPaths([
                    __DIR__ . '/src',
                    __DIR__ . '/tests',
                ])
                ->withCache(__DIR__ . '/.rector.cache')
                ->withSkip([
                    //__DIR__ . '/tests',
                    NewlineAfterStatementRector::class,
                    RenamePropertyToMatchTypeRector::class,
                    RenameVariableToMatchMethodCallReturnTypeRector::class,
                    RenameVariableToMatchNewTypeRector::class,
                    // Named-args on false/null/true break PHPUnit's MockObject
                    // stub methods (e.g. willReturn()), which forbid named
                    // arguments via @no-named-arguments — see PHPStan
                    // "argument.named" errors this previously caused.
                    AddNameToBooleanArgumentRector::class,
                    AddNameToNullArgumentRector::class,
                ])
                ->withPreparedSets(
                        deadCode: true,
                        codeQuality: true,
                        codingStyle: true,
                        typeDeclarations: true,
                        typeDeclarationDocblocks: true,
                        privatization: true,
                        naming: true,
                        namedArgs: true,
                        instanceOf: true,
                        earlyReturn: true,
                        phpunitCodeQuality: true,
                        phpunitNarrowAsserts: true,
                        phpunitMockToStub: true,
                )
                ->withSets([
                    PHPUnitSetList::PHPUNIT_130,
                ])
                ->withAttributesSets(phpunit: true)
                ->withComposerBased(phpunit: true)
                ->withSets(
                        [
                            LevelSetList::UP_TO_PHP_83,
                        ]
                )
;
