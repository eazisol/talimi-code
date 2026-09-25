<?php

namespace Database\Seeders;

use App\Enums\LectureStatus;
use App\Models\Book;
use App\Models\Course;
use App\Models\Flashcard;
use App\Models\FlashcardDeck;
use App\Models\Lecture;
use App\Models\Summary;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DemoStudentSeeder extends Seeder
{
    public function run(): void
    {
        // Create demo student
        $student = User::updateOrCreate(
            ['email' => 'demo@talimi.app'],
            [
                'name' => 'Demo Student',
                'password' => Hash::make('password'),
                'role' => 'student',
                'locale' => 'en',
                'country' => 'USA',
                'status' => 'active',
                'email_verified_at' => now(),
            ]
        );

        // Create a course for demo
        $course = Course::updateOrCreate(
            ['user_id' => $student->id, 'name' => 'Introduction to Computer Science'],
            ['color' => '#6366f1']
        );

        // Create 2 lectures with summaries
        $lectures = [
            [
                'title' => 'Variables and Data Types',
                'lecture_no' => 1,
                'language' => 'en',
                'status' => LectureStatus::Ready,
                'summary' => [
                    'title' => 'Variables and Data Types - Summary',
                    'content_markdown' => '# Variables and Data Types

## Overview
Variables are containers for storing data values. In programming, variables are essential for managing data and performing operations.

## Key Concepts

### Data Types
- **Integer**: Whole numbers (1, 42, -7)
- **Float**: Decimal numbers (3.14, -0.5)
- **String**: Text ("Hello, World!")
- **Boolean**: True/False values
- **Array**: Collections of items

### Variable Declaration
```python
name = "Alice"  # String
age = 25        # Integer
height = 5.7   # Float
is_student = True  # Boolean
```

### Best Practices
1. Use descriptive variable names
2. Choose appropriate data types
3. Initialize variables before use
4. Keep scope minimal

## Summary
Understanding variables and data types is fundamental to programming. Choose the right data type for your needs and follow naming conventions.',
                    'transcript' => 'Welcome to the first lecture on variables and data types. In this lesson, we will learn how to store and manipulate data using variables...',
                    'language' => 'en',
                    'tokens_used' => 1500,
                    'model' => 'gemini-3.6-flash',
                ],
                'flashcards' => [
                    ['front' => 'What is a variable?', 'back' => 'A container for storing data values that can be modified during program execution.'],
                    ['front' => 'What is an integer data type?', 'back' => 'A data type representing whole numbers without decimal points (e.g., 1, 42, -7).'],
                    ['front' => 'What is a string?', 'back' => 'A sequence of characters used to represent text (e.g., "Hello, World!").'],
                    ['front' => 'What is a boolean?', 'back' => 'A data type with only two possible values: true or false.'],
                    ['front' => 'Name 4 common data types', 'back' => 'Integer, Float, String, Boolean'],
                    ['front' => 'What is the correct way to declare a variable in Python?', 'back' => 'variable_name = value (e.g., name = "Alice")'],
                    ['front' => 'What is a float?', 'back' => 'A data type representing numbers with decimal points (e.g., 3.14, -0.5).'],
                    ['front' => 'Why use descriptive variable names?', 'back' => 'Makes code more readable and maintainable for developers.'],
                ],
            ],
            [
                'title' => 'Control Flow and Loops',
                'lecture_no' => 2,
                'language' => 'en',
                'status' => LectureStatus::Ready,
                'summary' => [
                    'title' => 'Control Flow and Loops - Summary',
                    'content_markdown' => '# Control Flow and Loops

## Overview
Control flow statements allow us to control the execution of code based on conditions and repeat code blocks using loops.

## Conditional Statements

### If-Else Statements
```python
if condition:
    # code block
elif another_condition:
    # another code block
else:
    # default code block
```

### Comparison Operators
- `==` Equal
- `!=` Not equal
- `>` Greater than
- `<` Less than
- `>=` Greater or equal
- `<=` Less or equal

## Loops

### For Loop
Used when you know the number of iterations:
```python
for i in range(5):
    print(i)
```

### While Loop
Used when the number of iterations is unknown:
```python
while condition:
    # code
```

### Loop Control
- **break**: Exit the loop early
- **continue**: Skip to next iteration

## Summary
Control flow and loops are essential for making decisions and repeating actions in code. Master these concepts to write efficient programs.',
                    'transcript' => 'In this lecture, we will explore control flow structures and loops. These are fundamental concepts that allow programs to make decisions...',
                    'language' => 'en',
                    'tokens_used' => 1800,
                    'model' => 'gemini-3.6-flash',
                ],
                'flashcards' => [
                    ['front' => 'What is control flow?', 'back' => 'The order in which code statements are executed, controlled by conditions and loops.'],
                    ['front' => 'What does the if-elif-else statement do?', 'back' => 'Executes different code blocks based on whether conditions are true or false.'],
                    ['front' => 'When should you use a for loop?', 'back' => 'When you know the exact number of iterations in advance.'],
                    ['front' => 'When should you use a while loop?', 'back' => 'When the number of iterations depends on a condition that may change during execution.'],
                    ['front' => 'What does the break statement do?', 'back' => 'Exits the loop immediately, skipping any remaining iterations.'],
                    ['front' => 'What does the continue statement do?', 'back' => 'Skips the rest of the current iteration and moves to the next one.'],
                    ['front' => 'What is the result of 5 == 5?', 'back' => 'True (the equality operator checks if values are equal).'],
                    ['front' => 'What is the difference between == and != ?', 'back' => '== checks equality, != checks inequality.'],
                    ['front' => 'What is an infinite loop?', 'back' => 'A loop that never terminates because its condition never becomes false.'],
                    ['front' => 'What is iteration?', 'back' => 'A single execution of the loop body.'],
                ],
            ],
        ];

        foreach ($lectures as $lectureData) {
            $summaryData = $lectureData['summary'];
            unset($lectureData['summary']);

            $flashcardsData = $lectureData['flashcards'];
            unset($lectureData['flashcards']);

            $lecture = Lecture::updateOrCreate(
                [
                    'user_id' => $student->id,
                    'course_id' => $course->id,
                    'lecture_no' => $lectureData['lecture_no'],
                ],
                array_merge($lectureData, [
                    'audio_path' => 'demo/lecture_' . $lectureData['lecture_no'] . '.mp3',
                    'audio_mime' => 'audio/mpeg',
                    'audio_size' => 1024000,
                ])
            );

            $summary = Summary::updateOrCreate(
                ['lecture_id' => $lecture->id],
                $summaryData
            );

            // Create flashcard deck
            $deck = FlashcardDeck::updateOrCreate(
                [
                    'user_id' => $student->id,
                    'lecture_id' => $lecture->id,
                ],
                ['name' => $lecture->title . ' - Flashcards', 'course_id' => $course->id]
            );

            foreach ($flashcardsData as $cardData) {
                Flashcard::updateOrCreate(
                    [
                        'deck_id' => $deck->id,
                        'front' => $cardData['front'],
                    ],
                    ['back' => $cardData['back'], 'source_summary_id' => $summary->id]
                );
            }
        }

        $this->command->info('Demo student created: demo@talimi.app / password');
    }
}
