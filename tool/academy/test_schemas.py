"""Checks docs/academy/schemas against the PHP validator (academyValidate) on synthetic bodies: both must agree."""
import glob, json, os, subprocess, sys, unittest
import jsonschema

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
SCHEMAS = {os.path.basename(p).split('.')[0]: json.load(open(p)) for p in glob.glob(ROOT + '/docs/academy/schemas/*.schema.json')}
L = lambda a: {'ar': a, 'en': a}
CASES = [
    ('lesson', True, {'id': 'FND-AQD-01', 'title': L('t'), 'blocks': [{'type': 'p'}]}),
    ('lesson', False, {'id': 'FND-AQD-1', 'title': L('t'), 'blocks': [{'type': 'p'}]}),
    ('lesson', False, {'id': 'FND-AQD-01', 'title': L('t'), 'blocks': []}),
    ('question', True, {'id': 'FND-AQD-01-Q01', 'type': 'true_false', 'prompt': L('q'), 'eligibleFor': ['lesson_quiz'],
                        'options': [{'id': 'T', 'text': L('a')}, {'id': 'F', 'text': L('b')}], 'answer': 'T'}),
    ('question', False, {'id': 'FND-AQD-01-Q01', 'type': 'bogus', 'prompt': L('q')}),
    ('question', False, {'id': 'FND-AQD-01-Q01', 'type': 'multiple_choice', 'prompt': L('q'), 'options': [{'id': 'O01', 'text': L('a')}]}),
    ('exam', True, {'id': 'FND-AQD-EXAM', 'questionCount': 10, 'passMark': 8}),
    ('flashcard', True, {'id': 'FND-AQD-01-R01', 'front': {'ar': 'a', 'en': 'a'}, 'back': {'ar': 'b', 'en': 'b'}}),
    ('flashcard', False, {'id': 'FND-AQD-01-X01', 'front': {}, 'back': {}}),
]

def php_ok(kind, body):
    code = ("require 'hosting/admin/academy-model.php'; echo json_encode(academyValidate($argv[1], json_decode($argv[2], true)));")
    out = subprocess.run(['php', '-r', code, kind, json.dumps(body)], cwd=ROOT, capture_output=True, text=True, check=True).stdout
    return json.loads(out) == []

class SchemaAgreement(unittest.TestCase):
    def test_all_schemas_are_valid(self):
        for name, s in SCHEMAS.items():
            jsonschema.Draft202012Validator.check_schema(s)

    def test_schema_and_php_agree(self):
        for kind, expected, body in CASES:
            v = jsonschema.Draft202012Validator(SCHEMAS[kind])
            self.assertEqual(v.is_valid(body), expected, f'schema {kind} {body}')
            self.assertEqual(php_ok(kind, body), expected, f'php {kind} {body}')

    def test_cross_field_rules_are_php_only(self):
        # passMark <= questionCount and distribution sums cannot be expressed in JSON Schema; the server enforces them.
        body = {'id': 'FND-AQD-EXAM', 'questionCount': 10, 'passMark': 11}
        self.assertTrue(jsonschema.Draft202012Validator(SCHEMAS['exam']).is_valid(body))
        self.assertFalse(php_ok('exam', body))

    def test_package_envelope(self):
        v = jsonschema.Draft202012Validator(SCHEMAS['package'])
        self.assertTrue(v.is_valid({'format': 'academy-package/1', 'items': []}))
        self.assertFalse(v.is_valid({'format': 'academy-package/2', 'items': []}))
        self.assertFalse(v.is_valid({'format': 'academy-package/1', 'items': [{'kind': 'nope', 'body': {'id': 'x'}}]}))

if __name__ == '__main__':
    unittest.main()
