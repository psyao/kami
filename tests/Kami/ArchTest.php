<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Identifier;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use Psyao\Kami\Admin\EntryForm;
use Psyao\Kami\Admin\EntryTable;
use Psyao\Kami\Content\Entry;
use Psyao\Kami\Content\Term;
use Psyao\Kami\Forms\Actions\SubmitForm;
use Symfony\Component\Console\Command\Command;

// The closed list of open classes (ADR 0029): a class outside `Internal` is final or abstract unless it is named here.
// Adding to this list opens a class to sites for good, so it is a reviewed change to the public API.
const OPEN_CLASSES = [
    Entry::class, // a type's `$model` extends it (ADR 0007)
    Term::class, // a Taxonomy's `$model` extends it (ADR 0007)
    EntryForm::class, // a site's own form (ADR 0007)
    EntryTable::class, // a site's own table (ADR 0007)
];

/**
 * The class names a type declaration mentions, unions and intersections included.
 *
 * @return list<string>
 */
function typeNames(?ReflectionType $type): array
{
    return match (true) {
        $type instanceof ReflectionNamedType => [$type->getName()],
        $type instanceof ReflectionUnionType, $type instanceof ReflectionIntersectionType => array_merge(...array_map(typeNames(...), $type->getTypes())),
        default => [],
    };
}

/**
 * The internal types a docblock's type tags name, written in full or through an alias the file imports.
 *
 * @param  array<string, string>  $imports  Internal classes the file imports, by alias.
 * @return list<string>
 */
function docTypeNames(string | false $docComment, array $imports): array
{
    preg_match_all('/(?<!\S)@(?:param|return|var|throws|extends|implements|mixin|method|property\S*|phpstan-\S+|psalm-\S+)\b[^\n]*/', (string) $docComment, $tags);
    $names = [];

    foreach ($tags[0] as $tag) {
        preg_match_all('/[\w\\\\]*\\\\Internal\\\\[\w\\\\]+/', $tag, $written);
        $names = [...$names, ...$written[0]];

        foreach ($imports as $alias => $name) {
            if (preg_match('/(?<![\w\\\\])' . $alias . '\b/', $tag)) {
                $names[] = $name;
            }
        }
    }

    return $names;
}

// Shared hosting disables them on the web SAPI, where a Tick runs Scheduled tasks in-process (ADR 0020).
arch('nothing starts a process')
    ->expect('Psyao\Kami')
    ->not->toUse(['exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen', 'Symfony\Component\Process', 'Illuminate\Process', 'Illuminate\Support\Facades\Process']);

arch('Filament stays in Admin (ADR 0011)')
    ->expect('Psyao\Kami')
    ->not->toUse('Filament')
    ->ignoring('Psyao\Kami\Admin');

// `ignoring()` skips dependencies as well as targets, so the rule above cannot also forbid Admin.
// The Workbench stands for the host application, whose panel provider adds Kami's plugin.
arch('only Admin uses Admin (ADR 0011)')
    ->expect('Psyao\Kami\Admin')
    ->toOnlyBeUsedIn(['Psyao\Kami\Admin', 'Workbench\App']);

// A Block is a core class: Filament's editor reaches it through a slot of the pool, one class each (ADR 0024).
arch('Blocks reach Filament only through the slot pool (ADR 0024)')
    ->expect('Filament\Forms\Components\RichEditor\RichContentCustomBlock')
    ->toOnlyBeUsedIn('Psyao\Kami\Admin\Internal\Blocks');

arch('every slot of the pool is a final BlockSlot (ADR 0024)')
    ->expect('Psyao\Kami\Admin\Internal\Blocks')
    ->classes()
    ->toExtend('Psyao\Kami\Admin\Internal\Blocks\BlockSlot')
    ->toBeFinal()
    ->ignoring('Psyao\Kami\Admin\Internal\Blocks\BlockSlot');

// Nothing in content, rendering or the admin reads Legacy ids.
arch('only Import uses Import (ADR 0026)')
    ->expect('Psyao\Kami\Import')
    ->toOnlyBeUsedIn('Psyao\Kami\Import');

it('marks every class under an Internal namespace @internal (ADR 0010)', function () {
    $unmarked = kamiClasses()
        ->filter(isInternal(...))
        ->reject(isMarkedInternal(...))
        ->map->getName();

    expect($unmarked->all())->toBe([]);
});

it('names no internal type in a public signature (ADR 0010)', function () {
    $leaks = [];

    foreach (publicClasses() as $class) {
        // Larastan reads PHPDoc types as the signature, so a site's code inherits them too.
        preg_match_all('/^use ([\w\\\\]+\\\\Internal\\\\([\w\\\\]+?))(?: as (\w+))?;/m', (string) file_get_contents((string) $class->getFileName()), $uses, PREG_SET_ORDER);
        $imports = collect($uses)->mapWithKeys(fn (array $use): array => [($use[3] ?? '') !== '' ? $use[3] : class_basename($use[1]) => $use[1]])->all();

        $named = [$class->getName() => [
            ...array_filter([$class->getParentClass() ? $class->getParentClass()->getName() : null]),
            ...$class->getInterfaceNames(),
            ...docTypeNames($class->getDocComment(), $imports),
        ]];

        // A protected member is reachable by a subclass, so it counts on an open class.
        $visible = $class->isFinal() ? ReflectionMethod::IS_PUBLIC : ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_PROTECTED;

        // A public method kept from sites is marked on itself (ADR 0010).
        foreach (array_filter($class->getMethods($visible), fn (ReflectionMethod $method): bool => ! isMarkedInternal($method)) as $method) {
            $named["{$class->getName()}::{$method->getName()}()"] = array_merge(
                typeNames($method->getReturnType()),
                docTypeNames($method->getDocComment(), $imports),
                ...array_map(fn (ReflectionParameter $parameter): array => typeNames($parameter->getType()), $method->getParameters()),
            );
        }

        foreach (array_filter($class->getProperties($visible), fn (ReflectionProperty $property): bool => ! isMarkedInternal($property)) as $property) {
            $named["{$class->getName()}::\${$property->getName()}"] = [...typeNames($property->getType()), ...docTypeNames($property->getDocComment(), $imports)];
        }

        foreach ($named as $element => $types) {
            foreach ($types as $type) {
                if (str_contains($type, '\\Internal\\')) {
                    $leaks[] = "{$element} names {$type}";
                }
            }
        }
    }

    expect(array_values(array_unique($leaks)))->toBe([]);
});

it('keeps every class final unless it is abstract or open (ADR 0029)', function () {
    $open = publicClasses()
        ->filter(fn (ReflectionClass $class): bool => ! $class->isInterface() && ! $class->isTrait() && ! $class->isEnum())
        ->reject(fn (ReflectionClass $class): bool => $class->isFinal() || $class->isAbstract() || in_array($class->getName(), OPEN_CLASSES, true))
        ->map->getName();

    expect($open->values()->all())->toBe([]);
});

it('gives every public class a PHPDoc summary, for the generated reference', function () {
    $undocumented = publicClasses()
        ->reject(fn (ReflectionClass $class): bool => (bool) preg_match('/^\/\*\*\s*(\*\s*)?[^@\s*]/', (string) $class->getDocComment()))
        ->map->getName();

    expect($undocumented->values()->all())->toBe([]);
});

it('describes every command', function () {
    $undescribed = kamiClasses()
        ->filter(fn (ReflectionClass $class): bool => $class->isSubclassOf(Command::class) && $class->isInstantiable())
        ->reject(fn (ReflectionClass $class): bool => resolve($class->getName())->getDescription() !== '')
        ->map->getName();

    expect($undescribed->values()->all())->toBe([]);
});

it('gives every public action exactly one past-tense event in its module\'s Events namespace (ADR 0029)', function () {
    $missing = publicClasses()
        ->filter(fn (ReflectionClass $class): bool => str_ends_with($class->getNamespaceName(), '\\Actions'))
        // It checks a visitor, then stores through `StoreSubmission`: its one event is `SubmissionStored`.
        ->reject(fn (ReflectionClass $action): bool => $action->getName() === SubmitForm::class)
        ->map(function (ReflectionClass $action): string {
            // `SaveEntry` → `EntrySaved`, `StoreSubmission` → `SubmissionStored`.
            [, $verb, $noun] = preg_split('/(?=[A-Z])/', $action->getShortName(), 3) + [2 => ''];
            $past = str_ends_with($verb, 'e') ? "{$verb}d" : "{$verb}ed";

            return Str::beforeLast($action->getNamespaceName(), '\\Actions') . "\\Events\\{$noun}{$past}";
        })
        ->reject(class_exists(...));

    expect($missing->values()->all())->toBe([]);
});

it('makes every event final readonly (ADR 0029)', function () {
    $mutable = publicClasses()
        ->filter(fn (ReflectionClass $class): bool => str_ends_with($class->getNamespaceName(), '\\Events'))
        ->reject(fn (ReflectionClass $class): bool => $class->isFinal() && $class->isReadOnly())
        ->map->getName();

    expect($mutable->values()->all())->toBe([]);
});

it('names no internal class in the published configuration, which a rename inside Kami would break (ADR 0010)', function () {
    expect(file_get_contents(dirname(__DIR__, 2) . '/config/kami.php'))->not->toContain('\\Internal\\');
});

// With several, Pest fails it only when every one is present: `toContain()` stops at the first one missing, which the negation takes for a pass.
it('gives a negated toContain() one value', function () {
    $parser = (new ParserFactory)->createForHostVersion();
    $several = [];

    foreach (File::allFiles(dirname(__DIR__)) as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $calls = (new NodeFinder)->find($parser->parse($file->getContents()) ?? [], fn (Node $node): bool => $node instanceof MethodCall
            && $node->name instanceof Identifier && in_array($node->name->name, ['toContain', 'toContainEqual'], true)
            && ($node->var instanceof PropertyFetch || $node->var instanceof MethodCall)
            && $node->var->name instanceof Identifier && $node->var->name->name === 'not'
            && (count($node->args) > 1 || ($node->args[0]->unpack ?? false)));

        foreach ($calls as $call) {
            $several[] = "{$file->getRelativePathname()}:{$call->name->getStartLine()}";
        }
    }

    expect($several)->toBe([]);
});
