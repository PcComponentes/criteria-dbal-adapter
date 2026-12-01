<?php

declare(strict_types=1);

namespace PcComponentes\CriteriaDBALAdapter\Criteria;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;
use Pccomponentes\Criteria\Domain\Criteria\Criteria;
use Pccomponentes\Criteria\Domain\Criteria\Filter;
use Pccomponentes\Criteria\Domain\Criteria\FilterInterface;
use Pccomponentes\Criteria\Domain\Criteria\FilterOperator;
use Pccomponentes\Criteria\Domain\Criteria\FilterVisitorInterface;
use Pccomponentes\Criteria\Domain\Criteria\Logic\AndFilter;
use Pccomponentes\Criteria\Domain\Criteria\Logic\Filter as LogicalFilter;
use Pccomponentes\Criteria\Domain\Criteria\Logic\OrFilter;
use Pccomponentes\Criteria\Domain\Criteria\Order;

final class DBALCriteriaVisitor implements FilterVisitorInterface
{
    private QueryBuilder $queryBuilder;
    private int $countParams;
    private array $criteriaToMapFields;

    public function __construct(QueryBuilder $queryBuilder, array $criteriaToMapFields = [])
    {
        $this->queryBuilder = $queryBuilder;
        $this->countParams = 0;
        $this->criteriaToMapFields = $criteriaToMapFields;
    }

    public function execute(Criteria $criteria): void
    {
        foreach ($criteria->filters() as $theFilter) {
            $this->queryBuilder->andWhere($this->buildExpression($theFilter));
        }

        if ($criteria->hasSorting()) {
            foreach ($criteria->sorting() as $order) {
                /** @var $order Order */
                $this->queryBuilder->addOrderBy(
                    $this->mapFieldValue($order->orderBy()->value()),
                    $order->orderType()->value(),
                );
            }
        }

        if (null !== $criteria->offset()) {
            $this->queryBuilder->setFirstResult($criteria->offset());
        }

        if (null !== $criteria->limit()) {
            $this->queryBuilder->setMaxResults($criteria->limit());
        }
    }

    public function visitAnd(AndFilter $filter): string
    {
        return $this->buildGroup($filter, ' AND ', '1=1');
    }

    public function visitOr(OrFilter $filter): string
    {
        return $this->buildGroup($filter, ' OR ', '1=0');
    }

    public function visitFilter(Filter $filter): string
    {
        $field = $filter->field()->value();
        $expression = $this->mapFieldValue($field) . ' ' . $this->mapOperator($filter);

        if (\in_array($filter->operator()->value(), [FilterOperator::IS_NULL, FilterOperator::IS_NOT_NULL], true)) {
            return $expression;
        }

        $parameter = $field . ++$this->countParams;

        $this->queryBuilder->setParameter(
            $parameter,
            $this->mapParameter($filter),
            $this->mapType($filter),
        );

        return $expression . ' ' . $this->parameterExpression($filter, ':' . $parameter);
    }

    private function buildGroup(LogicalFilter $filter, string $separator, string $emptyExpression): string
    {
        $expressions = [];

        foreach ($filter as $child) {
            $expressions[] = $this->buildExpression($child);
        }

        return [] === $expressions ? $emptyExpression : '( ' . \implode($separator, $expressions) . ' )';
    }

    private function parameterExpression(Filter $filter, string $parameterName): string
    {
        if (\in_array($filter->operator()->value(), [FilterOperator::IN, FilterOperator::NOT_IN], true)) {
            return '(' . $parameterName . ')';
        }

        return $parameterName;
    }

    private function buildExpression(FilterInterface $filter)
    {
        return $filter->accept($this);
    }

    private function mapType(Filter $filter): ?int
    {
        if (\in_array($filter->operator()->value(), [FilterOperator::IN, FilterOperator::NOT_IN], true)) {
            return Connection::PARAM_STR_ARRAY;
        }

        return null;
    }

    private function mapOperator(Filter $filter): string
    {
        return match ($filter->operator()->value()) {
            FilterOperator::CONTAINS => 'LIKE',
            FilterOperator::NOT_EQUAL => '<>',
            FilterOperator::GTE => '>=',
            FilterOperator::LTE => '<=',
            default => $filter->operator()->value(),
        };
    }

    private function mapParameter(Filter $filter)
    {
        if (FilterOperator::CONTAINS === $filter->operator()->value()) {
            return '%' . $filter->value()->value() . '%';
        }

        return $filter->value()->value();
    }

    private function mapFieldValue($value)
    {
        return \array_key_exists($value, $this->criteriaToMapFields)
            ? $this->criteriaToMapFields[$value]
            : $value;
    }
}
