Add-Type -AssemblyName System.Speech
$texts = @(
 @{n='lec1'; v='Microsoft Zira Desktop'; t='Photosynthesis is the process by which green plants convert light energy into chemical energy. In the chloroplast, chlorophyll absorbs sunlight. Water is split, oxygen is released, and carbon dioxide is fixed into glucose during the Calvin cycle. The light dependent reactions produce ATP and NADPH, which power the Calvin cycle.'},
 @{n='lec2'; v='Microsoft David Desktop'; t='The French Revolution began in seventeen eighty nine. Economic crisis, unequal taxation and Enlightenment ideas led the Third Estate to form the National Assembly. The storming of the Bastille on July fourteenth became a symbol of the end of absolute monarchy, followed by the Declaration of the Rights of Man.'},
 @{n='lec3'; v='Microsoft Zira Desktop'; t='In computer science, a binary search algorithm finds a target value in a sorted array. It compares the target to the middle element, then discards half of the array each step. Its time complexity is logarithmic, written as big O of log n, which is much faster than linear search for large inputs.'},
 @{n='lec4'; v='Microsoft David Desktop'; t='Newton second law states that force equals mass times acceleration. A net force on an object causes it to accelerate in the direction of the force. For example, pushing a cart with twice the force produces twice the acceleration, while doubling the mass halves the acceleration.'}
)
foreach ($x in $texts) {
  $s = New-Object System.Speech.Synthesis.SpeechSynthesizer
  $s.SelectVoice($x.v); $s.Rate = 0
  $s.SetOutputToWaveFile("$PWD\$($x.n).wav")
  $s.Speak($x.t); $s.Dispose()
}
