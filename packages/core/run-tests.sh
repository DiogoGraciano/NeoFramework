#!/bin/bash

# NeoFramework Core Test Runner
# Usage: ./run-tests.sh [option]

set -euo pipefail

RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
NC='\033[0m'

print_status() { echo -e "${BLUE}[INFO]${NC} $1"; }
print_success() { echo -e "${GREEN}[SUCCESS]${NC} $1"; }
print_error() { echo -e "${RED}[ERROR]${NC} $1"; }

PHPUNIT_BIN="./vendor/bin/phpunit"
if [ ! -x "$PHPUNIT_BIN" ] && [ -x "../../vendor/bin/phpunit" ]; then
    PHPUNIT_BIN="../../vendor/bin/phpunit"
fi

check_phpunit() {
    if [ ! -x "$PHPUNIT_BIN" ]; then
        print_error "PHPUnit not found. Please run 'composer install' first."
        exit 1
    fi
}

show_help() {
    echo "NeoFramework Core Test Runner"
    echo ""
    echo "Usage: $0 [option]"
    echo ""
    echo "Options:"
    echo "  all              Run all non-runtime tests (default)"
    echo "  request          Run Request tests only"
    echo "  response         Run Response tests only"
    echo "  controller       Run Controller tests only"
    echo "  router           Run Router tests only"
    echo "  jobs             Run Jobs tests only"
    echo "  coverage         Run tests with HTML coverage report (requires pcov)"
    echo "  coverage-text    Run tests with text coverage report (requires pcov)"
    echo "  quick            Run tests without coverage"
    echo "  testdox          Run tests with readable testdox output"
    echo "  help             Show this help message"
}

run_filter() {
    local name=$1
    local pattern=$2
    print_status "Running $name tests..."
    "$PHPUNIT_BIN" --exclude-group runtime --filter "$pattern"
}

main() {
    check_phpunit

    case "${1:-all}" in
        "all")
            print_status "Running all non-runtime tests..."
            "$PHPUNIT_BIN" --exclude-group runtime
            ;;
        "request")
            run_filter "Request" "NeoFrameworkRequest"
            ;;
        "response")
            run_filter "Response" "NeoFrameworkResponse"
            ;;
        "controller")
            run_filter "Controller" "NeoFrameworkController"
            ;;
        "router")
            run_filter "Router" "NeoFrameworkRouter|NeoFrameworkRouting"
            ;;
        "jobs")
            run_filter "Jobs" "NeoFrameworkJob"
            ;;
        "coverage")
            print_status "Running tests with HTML coverage report..."
            php -d pcov.enabled=1 "$PHPUNIT_BIN" --exclude-group runtime --coverage-html coverage-html
            print_success "Coverage report generated in coverage-html/"
            ;;
        "coverage-text")
            print_status "Running tests with text coverage report..."
            php -d pcov.enabled=1 "$PHPUNIT_BIN" --exclude-group runtime --coverage-text
            ;;
        "quick")
            print_status "Running tests without coverage..."
            "$PHPUNIT_BIN" --exclude-group runtime --no-coverage
            ;;
        "testdox"|"verbose")
            print_status "Running tests with testdox output..."
            "$PHPUNIT_BIN" --exclude-group runtime --testdox
            ;;
        "help"|"-h"|"--help")
            show_help
            exit 0
            ;;
        *)
            print_error "Unknown option: $1"
            echo ""
            show_help
            exit 1
            ;;
    esac

    print_success "Tests completed successfully!"
}

main "$@"
