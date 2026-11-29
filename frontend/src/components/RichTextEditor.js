import ReactQuill from 'react-quill-new';

const modules = {
    toolbar: [
        [{header: [1, 2, false]}],
        ['bold', 'italic', 'underline', 'strike'],
        [{list: 'ordered'}, {list: 'bullet'}],
        ['blockquote', 'link'],
        ['clean'],
    ],
};

const formats = ['header', 'bold', 'italic', 'underline', 'strike', 'list', 'blockquote', 'link'];

export default function RichTextEditor({id, value, onChange, invalid = false}) {
    return (
        <div className={`notification-rich-editor${invalid ? ' is-invalid' : ''}`}>
            <ReactQuill
                id={id}
                theme="snow"
                value={value}
                onChange={onChange}
                modules={modules}
                formats={formats}
            />
        </div>
    );
}
