<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Mcp\Reports\FinanceReports;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use LengthException;
use LogicException;
use Override;
use Throwable;

#[IsReadOnly, IsDestructive(false), IsOpenWorld(false), IsIdempotent]
final class FinanceTool extends Tool
{
    /** @param list<string> $fields */
    public function __construct(string $name, string $description, private readonly array $fields = [])
    {
        $this->name = $name;
        $this->title = str($name)->headline()->toString();
        $this->description = $description;
    }

    #[Override]
    public function toArray(): array
    {
        $tool = parent::toArray();
        $tool['inputSchema']['additionalProperties'] = false;
        $tool['securitySchemes'] = $tool['_meta']['securitySchemes'] = [
            ['type' => 'oauth2', 'scopes' => ['finance:read']],
        ];

        return $tool;
    }

    #[Override]
    public function schema(JsonSchema $schema): array
    {
        $properties = [];
        foreach ($this->fields as $field) {
            $properties[$field] = match ($field) {
                'start', 'end' => $schema->string()->format('date')->required()->description('Inclusive YYYY-MM-DD through London today, maximum 366 days.'),
                'month' => $schema->string()->pattern('^[0-9]{4}-(0[1-9]|1[0-2])$')->description('YYYY-MM, defaults to current London month. No future months.'),
                'category' => $schema->string()->min(1)->max(60)->description('Exact parent label, case insensitive, or Uncategorised.'),
                'merchant' => $schema->string()->min(2)->max(50)->description('Literal text in description. No separate merchant field.'),
                'group_by' => $schema->string()->enum(['month', 'category']),
                'direction' => $schema->string()->enum(['income', 'expense']),
                'page' => $schema->integer()->min(1)->max(500)->default(1)->description('One-based page, see next_page.'),
                'days' => $schema->integer()->min(1)->max(90)->default(30)->description('Calendar days starting today.'),
                'min_pence', 'max_pence' => $schema->integer()->min(0)->max(999999999999)->description('Inclusive absolute GBP pence.'),
                default => throw new LogicException('Unknown tool field.'),
            };
        }

        return $properties;
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $user = $request->user('finance');
        if (!$user instanceof User || !$user->tokenCan('finance:read')) {
            return Response::error('Authorisation required.');
        }

        $args = $request->all();
        $rules = [
            'start' => 'required|string|date_format:Y-m-d',
            'end' => 'required|string|date_format:Y-m-d',
            'month' => 'sometimes|required|string|date_format:Y-m',
            'group_by' => 'sometimes|required|string|in:month,category',
            'category' => 'sometimes|required|string|max:60',
            'merchant' => ['sometimes', 'required', 'string', 'min:2', 'max:50', "regex:/^[\\pL &'.-]+$/uD"],
            'direction' => 'sometimes|required|string|in:income,expense',
            'min_pence' => 'integer:strict|between:0,999999999999',
            'max_pence' => 'integer:strict|between:0,999999999999',
            'page' => 'integer:strict|between:1,500',
            'days' => 'integer:strict|between:1,90',
        ];
        if (array_diff(array_keys($args), $this->fields)
            || Validator::make($args, array_intersect_key($rules, array_flip($this->fields)))->fails()
            || (isset($args['min_pence'], $args['max_pence']) && $args['min_pence'] > $args['max_pence'])) {
            return Response::error('Invalid arguments. Use only the documented filters, formats and limits.');
        }

        try {
            $reports = new FinanceReports($user, CarbonImmutable::now('Europe/London'));

            return Response::structured($reports->run($this->name, $args));
        } catch (InvalidArgumentException) {
            return Response::error('Use valid dates from 2000 through today, in order, at most 366 days inclusive.');
        } catch (LengthException) {
            return Response::error('Report exceeds safe limits. Narrow the period. No partial totals returned.');
        } catch (Throwable) {
            return Response::error('Report unavailable. No financial conclusions can be drawn.');
        }
    }
}
