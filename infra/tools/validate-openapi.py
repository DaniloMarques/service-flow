#!/usr/bin/env python3
"""Validates the OpenAPI contract and every example in it.

1. openapi-spec-validator checks the document as OpenAPI 3.1 (structure and every $ref).
2. Every example (media type, parameter, header and schema examples) is validated against its own schema
   with jsonschema (Draft 2020-12, format checks on). The exit code is 1 on any problem.

Usage: python validate-openapi.py [path/to/openapi.yaml]
"""
import sys

import yaml
from jsonschema import Draft202012Validator, FormatChecker
from openapi_spec_validator import validate
from referencing import Registry, Resource
from referencing.jsonschema import DRAFT202012

path = sys.argv[1] if len(sys.argv) > 1 else "docs/architecture/api/openapi/openapi.yaml"
with open(path, encoding="utf-8") as handle:
    doc = yaml.safe_load(handle)

validate(doc)
print(f"openapi-spec-validator: {path} is a valid OpenAPI {doc['openapi']} document")

BASE = "urn:serviceflow:openapi"
registry = Registry().with_resource(BASE, Resource.from_contents(doc, default_specification=DRAFT202012))
checker = FormatChecker()
count = 0
failures = []


def pointer(parts):
    return "#/" + "/".join(str(p).replace("~", "~0").replace("/", "~1") for p in parts)


def check(parts, value, where):
    """Validates one example value against the schema located at the JSON pointer made from parts."""
    global count
    count += 1
    validator = Draft202012Validator({"$ref": BASE + pointer(parts)}, registry=registry, format_checker=checker)
    errors = sorted(validator.iter_errors(value), key=lambda e: list(e.path))
    if errors:
        failures.append(f"{where}: {errors[0].message} (at {list(errors[0].path)})")


def examples_of(node):
    """Yields (label, value) of the example and examples keywords of a media type, parameter or header."""
    if "example" in node:
        yield "example", node["example"]
    named = node.get("examples")
    if isinstance(named, dict):
        for name, item in named.items():
            if isinstance(item, dict) and "value" in item:
                yield f"examples/{name}", item["value"]


def resolve(ref):
    """Returns (node, parts) of a local $ref such as #/components/responses/NotFound."""
    parts = [part.replace("~1", "/").replace("~0", "~") for part in ref[2:].split("/")]
    node = doc
    for part in parts:
        node = node[part]
    return node, parts


REUSABLE = ("responses", "parameters", "headers", "requestBodies")


def walk(node, parts):
    if isinstance(node, dict):
        ref = node.get("$ref")
        # A reusable response, parameter, header or request body is checked at each use, as a client would meet it
        if isinstance(ref, str) and ref.startswith("#/components/") and ref.split("/")[2] in REUSABLE:
            target, target_parts = resolve(ref)
            walk(target, target_parts)
            return
        # media type, parameter or header with its own schema
        if isinstance(node.get("schema"), dict) and ("example" in node or isinstance(node.get("examples"), dict)):
            for label, value in examples_of(node):
                check(parts + ["schema"], value, pointer(parts + [label]))
        # schema object with examples (Draft 2020-12 keyword, a list)
        if "type" in node or "properties" in node or "$ref" in node or "allOf" in node or "oneOf" in node:
            if "example" in node and "schema" not in node:
                check(parts, node["example"], pointer(parts + ["example"]))
            if isinstance(node.get("examples"), list):
                for index, value in enumerate(node["examples"]):
                    check(parts, value, pointer(parts + ["examples", index]))
        for key, child in node.items():
            walk(child, parts + [key])
    elif isinstance(node, list):
        for index, child in enumerate(node):
            walk(child, parts + [index])


# The walk starts at the document root, so `components` is visited directly too: an example inside a response or parameter that
# no operation references is checked as well (a corrupted copy makes it report the invalid example)
walk(doc, [])
valid = count - len(failures)
print(f"examples (reusable parts counted at each use): {count} checked, {valid} valid, {len(failures)} invalid")
for failure in failures[:20]:
    print("  invalid:", failure)
sys.exit(1 if failures else 0)
